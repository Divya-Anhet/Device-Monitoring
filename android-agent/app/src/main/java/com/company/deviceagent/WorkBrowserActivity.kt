package com.company.deviceagent

import android.app.Activity
import android.app.AlertDialog
import android.app.DownloadManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.text.InputType
import android.view.ViewGroup.LayoutParams.MATCH_PARENT
import android.webkit.URLUtil
import android.webkit.WebResourceRequest
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.LinearLayout
import android.widget.Toast
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import org.json.JSONArray

class WorkBrowserActivity : Activity() {
    private lateinit var webView: WebView
    private var navigation = 0
    private val nonContentTags = Regex("""<(head|style|script|noscript)\b[^>]*>.*?</\1\s*>""",
        setOf(RegexOption.IGNORE_CASE, RegexOption.DOT_MATCHES_ALL))
    private val policyChanged: () -> Unit = { runOnUiThread { if (!isDestroyed && !isFinishing) recreate() } }

    private fun restrictedView(layout: LinearLayout, address: android.widget.EditText, policy: WebsitePolicy.Snapshot) {
        val content = Ui.text(this, "Enter an approved HTTPS website.", 16f).apply {
            movementMethod = android.text.method.LinkMovementMethod.getInstance()
        }
        fun open(raw: String) {
            val selection = ++navigation
            content.text = "Loading website…"
            Thread {
                val result = runCatching { WebsitePolicy.fetch(raw, policy) }
                runOnUiThread {
                    if (isDestroyed || isFinishing || selection != navigation || !canOpen() ||
                        WebsitePolicy.current()?.revision != policy.revision) return@runOnUiThread
                    result.fold(onSuccess = { (url, html) ->
                        address.setText(url.toString())
                        // Text rendering has no network or script engine. Omit source-only elements from the text.
                        val rendered = android.text.SpannableString(android.text.Html.fromHtml(nonContentTags.replace(html, ""), 0))
                        rendered.getSpans(0, rendered.length, android.text.style.URLSpan::class.java).forEach { link ->
                            val start = rendered.getSpanStart(link)
                            val end = rendered.getSpanEnd(link)
                            rendered.removeSpan(link)
                            rendered.setSpan(object : android.text.style.ClickableSpan() {
                                override fun onClick(widget: android.view.View) {
                                    val target = url.resolve(link.url)
                                    if (target == null) toast("This link is unavailable in restricted browsing.")
                                    else open(target.toString())
                                }
                            }, start, end, android.text.Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
                        }
                        content.text = rendered
                        BrowserEventQueue.enqueueVisit(url.newBuilder().encodedPath("/").query(null).fragment(null).build().toString(), null)
                    }, onFailure = {
                        content.text = if (it is SecurityException) {
                            "Access restricted. This website is not permitted by your organization’s policy."
                        } else {
                            "This page could not be displayed. Restricted browsing supports HTTPS text pages and links."
                        }
                    })
                }
            }.start()
        }
        layout.addView(Ui.text(this, "Restricted Work Browser", 22f))
        layout.addView(Ui.text(this, "Interactive pages, forms, scripts and downloads are unavailable in this mode.", 13f))
        layout.addView(address)
        layout.addView(Ui.button(this, "Open website") {
            val input = address.text.toString().trim()
            open(if ("://" in input) input else "https://$input")
        })
        layout.addView(android.widget.ScrollView(this).apply { addView(content) },
            LinearLayout.LayoutParams(MATCH_PARENT, 0, 1f))
        setContentView(layout)
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!canOpen()) {
            finish()
            return
        }
        val layout = Ui.root(this)
        val address = Ui.input(this, "Work website address").apply {
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_URI
        }
        WebsitePolicy.onChanged = policyChanged
        val policy = WebsitePolicy.current()
        val reporting = Ui.text(this, "", 13f)
        val reportButton = Ui.button(this, "") {
            if (Store.browserToken.isBlank()) {
                askToEnableReporting()
            } else {
                BrowserEventQueue.clear()
                refreshReporting()
            }
        }
        if (policy != null && policy.mode != "unrestricted") {
            statusView = reporting
            reportingButton = reportButton
            layout.addView(reporting)
            layout.addView(reportButton)
            restrictedView(layout, address, policy)
            refreshReporting()
            return
        }
        layout.addView(Ui.text(this, "Work Browser", 22f))
        layout.addView(reporting)
        layout.addView(reportButton)
        layout.addView(address)
        layout.addView(Ui.button(this, "Open website") {
            val input = address.text.toString().trim()
            val candidate = if ("://" in input) input else "https://$input"
            val url = workUrl(candidate)
            if (url == null) toast("Enter a valid HTTPS website address.") else webView.loadUrl(url)
        })
        webView = WebView(this).apply {
            settings.javaScriptEnabled = true
            settings.domStorageEnabled = true
            settings.allowFileAccess = false
            settings.allowContentAccess = false
            settings.mixedContentMode = android.webkit.WebSettings.MIXED_CONTENT_NEVER_ALLOW
            settings.javaScriptCanOpenWindowsAutomatically = false
            webViewClient = object : WebViewClient() {
                override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean =
                    request.isForMainFrame && (workUrl(request.url.toString()) == null || !canOpen())

                override fun onPageCommitVisible(view: WebView, url: String) {
                    if (!canOpen()) {
                        finish()
                        return
                    }
                    val page = workUrl(url) ?: return
                    address.setText(page)
                    refreshReporting()
                }

                override fun onPageFinished(view: WebView, url: String) {
                    if (!canOpen()) {
                        finish()
                        return
                    }
                    val page = workUrl(url) ?: return
                    address.setText(page)
                    BrowserEventQueue.enqueueVisit(page, view.title)
                    refreshReporting()
                }
            }
            setDownloadListener { url, _, disposition, mime, _ -> download(url, disposition, mime) }
        }
        layout.addView(webView, LinearLayout.LayoutParams(MATCH_PARENT, 0, 1f))
        setContentView(layout)
        statusView = reporting
        reportingButton = reportButton
        refreshReporting()
    }

    private var statusView: android.widget.TextView? = null
    private var reportingButton: android.widget.Button? = null

    override fun onResume() {
        super.onResume()
        if (!canOpen()) finish() else refreshReporting()
    }

    private fun canOpen() = Store.enrolled && !Store.effectiveLocked && Api.isHttps(Store.serverUrl)

    private fun refreshReporting() {
        val enabled = Store.browserToken.isNotBlank()
        statusView?.text = if (enabled) {
            if (WebsitePolicy.current()?.mode in listOf("allowlist", "blocklist")) {
                "Reporting is active. IT receives allowed and blocked website hostnames for restricted browsing."
            } else {
                "Monitored Work Browser: Reporting is ACTIVE (URLs, page titles, and Work Browser downloads are logged to IT)."
            }
        } else {
            "Work Browser: Reporting is OFF (browsing in this window is not being reported)."
        }
        reportingButton?.text = if (enabled) "Stop reporting" else "Enable reporting"
    }

    private fun askToEnableReporting() {
        val tokenInput = Ui.input(this, "One-time dashboard browser key").apply {
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_PASSWORD
        }
        val fields = Ui.root(this).apply { addView(tokenInput) }
        AlertDialog.Builder(this)
            .setTitle("Enable Work Browser reporting?")
            .setMessage("IT receives visited addresses without query strings, page titles and download metadata in normal Work Browser mode. In restricted mode IT receives hostnames and allowed or blocked decisions. Use Stop reporting to turn it off.")
            .setView(fields)
            .setNegativeButton("Cancel", null)
            .setPositiveButton("Enable") { _, _ -> enableReporting(tokenInput.text.toString().trim()) }
            .show()
    }

    private fun enableReporting(key: String) {
        if (!Regex("browser_[a-zA-Z0-9]{48}").matches(key)) {
            toast("Enter the browser key from this device's dashboard record.")
            return
        }
        val server = Store.serverUrl
        val uid = Store.deviceUid
        val token = Store.deviceToken
        reportingButton?.isEnabled = false
        Thread {
            val result = runCatching { Api.browserActivity(server, uid, key, JSONArray()) }.getOrNull()
            runOnUiThread {
                if (isFinishing || isDestroyed) return@runOnUiThread
                reportingButton?.isEnabled = true
                if (result?.code == 204 && canOpen() && BrowserEventQueue.enable(key, token, server, uid, result.browserScope)) {
                    refreshReporting()
                    if (BrowserEventQueue.hasQuarantinedReports()) {
                        toast("Previous unverified reports were kept on this device and will not be uploaded.")
                    }
                } else {
                    toast(when {
                        result?.code == 401 -> "Browser key rejected. Ask IT for a new key for this device."
                        result?.code == 204 && BrowserEventQueue.hasHeldReports() ->
                            "Queued reports from an unverified enrollment were kept. Reporting remains off."
                        else -> "Could not enable reporting. Check your connection and try again."
                    })
                }
            }
        }.start()
    }

    private fun download(rawUrl: String, disposition: String?, mime: String?) {
        if (!canOpen()) return
        val url = workUrl(rawUrl) ?: return
        val fileName = URLUtil.guessFileName(url, disposition, mime)
            .substringAfterLast('/').substringAfterLast('\\')
            .filterNot { it.isISOControl() }.trim().takeLast(180)
            .takeIf { it.isNotEmpty() && it != "." && it != ".." } ?: "download"
        val key = Store.browserToken
        val result = runCatching {
            val request = DownloadManager.Request(Uri.parse(url))
                .setTitle(fileName)
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
            val localName = "${java.util.UUID.randomUUID()}/$fileName"
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                request.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, "Work Browser/$localName")
            } else {
                request.setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, localName)
            }
            val id = getSystemService(DownloadManager::class.java).enqueue(request)
            BrowserEventQueue.trackDownload(id, fileName, url, mime, key)
        }
        toast(if (result.isSuccess) "Download started. Check Android notifications." else "Android could not start this download.")
    }

    private fun workUrl(value: String): String? = value.toHttpUrlOrNull()
        ?.takeIf { it.isHttps && it.username.isEmpty() && it.password.isEmpty() }
        ?.toString()

    private fun toast(message: String) = Toast.makeText(this, message, Toast.LENGTH_LONG).show()

    override fun onBackPressed() {
        if (::webView.isInitialized && webView.canGoBack()) webView.goBack() else super.onBackPressed()
    }

    override fun onDestroy() {
        if (WebsitePolicy.onChanged === policyChanged) WebsitePolicy.onChanged = null
        navigation++
        if (::webView.isInitialized) {
            (webView.parent as? LinearLayout)?.removeView(webView)
            webView.destroy()
        }
        super.onDestroy()
    }
}
