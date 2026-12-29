package com.company.deviceagent

import android.app.Activity
import android.app.Instrumentation
import android.content.Intent
import android.graphics.Bitmap
import android.os.Bundle
import android.view.View
import android.view.ViewGroup
import android.widget.Button
import android.widget.EditText
import android.widget.TextView
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.io.FileOutputStream

/** Runs only in the QA APK's instrumentation process on a disposable emulator. */
class WebsiteBrowserInstrumentation : Instrumentation() {
    private var recheck = false

    override fun onCreate(arguments: Bundle?) {
        super.onCreate(arguments)
        recheck = arguments?.getString("recheck") == "true"
        start()
    }

    override fun onStart() {
        val result = Bundle()
        var activity: Activity? = null
        try {
            check(android.os.Build.HARDWARE == "ranchu" && android.os.Build.VERSION.SDK_INT == 34 &&
                BuildConfig.DEBUG && BuildConfig.SERVER_URL == "https://qa.example.test") {
                "Dedicated Android 14 QA emulator and the reserved QA URL are required"
            }
            waitForIdleSync()
            runOnMainSync { Store.init(targetContext) }
            if (recheck) {
                check(Store.deviceUid == "DEV-WEBQATEST" && Store.deviceToken == "qa-browser-fixture")
                check(WebsitePolicy.current()?.mode == "allowlist") { "Allowlist was not retained on disk" }
                val reopened = startActivitySync(Intent(targetContext, WorkBrowserActivity::class.java)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
                activity = reopened
                navigate(reopened, "https://example.com.example.org")
                awaitText(reopened, "Access restricted.")
                capture("WA-AND-03_reboot_policy_retained.png")
                navigate(reopened, "https://example.com")
                awaitText(reopened, "This domain is for use", "color-scheme")
                capture("WA-AND-02_allowed.png")
                result.putString("stream", "PASS: Cached allowlist retained after restart, blocked a look-alike hostname and rendered the approved page without stylesheet text.\n")
                finish(Activity.RESULT_OK, result)
                return
            }
            check(!Store.enrolled) { "Fresh QA agent installation required" }
            Store.serverUrl = BuildConfig.SERVER_URL
            Store.deviceUid = "DEV-WEBQATEST"
            Store.deviceToken = "qa-browser-fixture"
            val rule = JSONObject().put("host", "example.com").put("subdomains", false)
                .put("port", JSONObject.NULL).put("path", JSONObject.NULL)
            check(Store.saveWebsitePolicy(JSONObject().put("revision", 1)
                .put("mode", "allowlist").put("rules", JSONArray().put(rule)).toString()))
            activity = startActivitySync(Intent(targetContext, WorkBrowserActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
            navigate(activity, "https://example.org")
            awaitText(activity, "Access restricted.")
            capture("WA-AND-01_blocked.png")

            navigate(activity, "https://example.com")
            awaitText(activity, "This domain is for use", "color-scheme")
            capture("WA-AND-02_allowed.png")
            result.putString("stream", "PASS: Blocked unapproved hostname and opened approved HTTPS page in Work Browser.\n")
            finish(Activity.RESULT_OK, result)
        } catch (error: Throwable) {
            runCatching { capture("WA-AND-04_diagnostic.png") }
            result.putString("stream", "FAIL: ${error.message}\n")
            finish(Activity.RESULT_CANCELED, result)
        } finally {
            activity?.let { runOnMainSync { it.finish() } }
        }
    }

    private fun navigate(activity: Activity, destination: String) = runOnMainSync {
        val children = tree(activity.window.decorView).toList()
        children.filterIsInstance<EditText>().single().setText(destination)
        children.filterIsInstance<Button>().single { it.text == "Open website" }.performClick()
    }

    private fun awaitText(activity: Activity, text: String, excluded: String? = null) {
        repeat(70) {
            var found = false
            runOnMainSync {
                found = tree(activity.window.decorView).filterIsInstance<TextView>().any {
                    it.text.contains(text) && (excluded == null || !it.text.contains(excluded))
                }
            }
            if (found) return
            Thread.sleep(250)
        }
        var observed = ""
        runOnMainSync {
            observed = tree(activity.window.decorView).filterIsInstance<TextView>()
                .joinToString(" | ") { it.text.toString().take(120) }
        }
        error("Expected on-screen text: $text. Observed: $observed")
    }

    private fun capture(name: String) {
        waitForIdleSync()
        // Wait for the compositor to present the frame after the TextView update.
        android.os.SystemClock.sleep(750)
        val folder = checkNotNull(targetContext.getExternalFilesDir(null))
        val screenshot = checkNotNull(uiAutomation.takeScreenshot())
        FileOutputStream(File(folder, name)).use { check(screenshot.compress(Bitmap.CompressFormat.PNG, 100, it)) }
    }

    private fun tree(view: View): Sequence<View> = sequence {
        yield(view)
        if (view is ViewGroup) {
            for (index in 0 until view.childCount) yieldAll(tree(view.getChildAt(index)))
        }
    }
}
