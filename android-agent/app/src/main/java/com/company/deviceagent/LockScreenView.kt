package com.company.deviceagent

import android.content.Context
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.text.InputFilter
import android.text.InputType
import android.view.Gravity
import android.view.KeyEvent
import android.view.View
import android.view.WindowInsets
import android.view.inputmethod.EditorInfo
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView

/**
 * Shared full-screen lock UI rendered in both OverlayLockManager (TYPE_APPLICATION_OVERLAY)
 * and LockActivity (LockTask / fallback activity).
 */
object LockScreenView {
    private val mainHandler = Handler(Looper.getMainLooper())

    fun build(context: Context): View {
        val density = context.resources.displayMetrics.density
        val pad = (24 * density).toInt()
        val gap = (12 * density).toInt()

        val rootScroll = ScrollView(context).apply {
            isFillViewport = true
            setBackgroundColor(Color.parseColor("#0F172A"))
            isFocusable = true
            isFocusableInTouchMode = true
            setOnApplyWindowInsetsListener { v, insets ->
                @Suppress("DEPRECATION")
                val imeBottom = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                    insets.getInsets(WindowInsets.Type.ime()).bottom
                } else {
                    insets.systemWindowInsetBottom
                }
                v.setPadding(0, 0, 0, imeBottom)
                insets
            }
            setOnKeyListener { _, keyCode, _ ->
                keyCode == KeyEvent.KEYCODE_BACK ||
                    keyCode == KeyEvent.KEYCODE_HOME ||
                    keyCode == KeyEvent.KEYCODE_APP_SWITCH
            }
        }

        val container = LinearLayout(context).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER
            setPadding(pad, pad, pad, pad)
        }

        val orgLabel = TextView(context).apply {
            text = "ORGANIZATION MANAGED DEVICE"
            setTextColor(Color.parseColor("#94A3B8"))
            textSize = 13f
            typeface = Typeface.DEFAULT_BOLD
            gravity = Gravity.CENTER
            letterSpacing = 0.12f
        }

        val titleView = TextView(context).apply {
            tag = "lock_title"
            setTextColor(Color.WHITE)
            textSize = 24f
            typeface = Typeface.DEFAULT_BOLD
            gravity = Gravity.CENTER
            setPadding(0, gap, 0, gap / 2)
        }

        val messageView = TextView(context).apply {
            tag = "lock_msg"
            setTextColor(Color.parseColor("#E2E8F0"))
            textSize = 16f
            gravity = Gravity.CENTER
            setPadding(0, 0, 0, gap * 2)
        }

        val onlineNoticeView = TextView(context).apply {
            tag = "online_notice"
            text = "Device is online.\nAsk your administrator to unlock from the dashboard."
            setTextColor(Color.parseColor("#94A3B8"))
            textSize = 14f
            gravity = Gravity.CENTER
            setPadding(0, 0, 0, gap)
        }

        val card = LinearLayout(context).apply {
            tag = "offline_unlock_card"
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding((20 * density).toInt(), (20 * density).toInt(), (20 * density).toInt(), (20 * density).toInt())
            background = GradientDrawable().apply {
                setColor(Color.parseColor("#1E293B"))
                cornerRadius = 16 * density
                setStroke((1 * density).toInt(), Color.parseColor("#334155"))
            }
        }

        val cardHeader = TextView(context).apply {
            text = "Offline Administrator Unlock"
            setTextColor(Color.WHITE)
            textSize = 16f
            typeface = Typeface.DEFAULT_BOLD
            gravity = Gravity.CENTER
        }

        val reenrollNotice = TextView(context).apply {
            tag = "reenroll_notice"
            text = "Offline unlock unavailable — re-enroll required.\nConnect to the server or contact IT support."
            setTextColor(Color.parseColor("#FCA5A5"))
            textSize = 14f
            gravity = Gravity.CENTER
            setPadding(0, gap, 0, gap / 2)
        }

        val challengeCaption = TextView(context).apply {
            tag = "challenge_caption"
            text = "Challenge Code (give to IT Admin)"
            setTextColor(Color.parseColor("#94A3B8"))
            textSize = 13f
            gravity = Gravity.CENTER
            setPadding(0, gap, 0, (4 * density).toInt())
        }

        val challengeView = TextView(context).apply {
            tag = "challenge_value"
            setTextColor(Color.parseColor("#38BDF8"))
            textSize = 30f
            typeface = Typeface.MONOSPACE
            gravity = Gravity.CENTER
            letterSpacing = 0.18f
            setPadding(0, 0, 0, gap)
        }

        val codeInput = EditText(context).apply {
            tag = "unlock_input"
            hint = "Enter 8-digit unlock code"
            setHintTextColor(Color.parseColor("#64748B"))
            setTextColor(Color.WHITE)
            textSize = 20f
            typeface = Typeface.MONOSPACE
            gravity = Gravity.CENTER
            inputType = InputType.TYPE_CLASS_NUMBER
            imeOptions = EditorInfo.IME_ACTION_DONE
            filters = arrayOf(InputFilter.LengthFilter(8))
            isSingleLine = true
            setPadding((14 * density).toInt(), (12 * density).toInt(), (14 * density).toInt(), (12 * density).toInt())
            background = GradientDrawable().apply {
                setColor(Color.parseColor("#0F172A"))
                cornerRadius = 10 * density
                setStroke((1 * density).toInt(), Color.parseColor("#475569"))
            }
        }

        val submitBtn = Button(context).apply {
            tag = "unlock_btn"
            text = "Verify & Unlock"
            setTextColor(Color.WHITE)
            textSize = 15f
            typeface = Typeface.DEFAULT_BOLD
            background = GradientDrawable().apply {
                setColor(Color.parseColor("#2563EB"))
                cornerRadius = 10 * density
            }
        }
        val btnParams = LinearLayout.LayoutParams(
            LinearLayout.LayoutParams.MATCH_PARENT,
            LinearLayout.LayoutParams.WRAP_CONTENT
        ).apply { topMargin = gap }

        val statusView = TextView(context).apply {
            tag = "unlock_status"
            textSize = 14f
            gravity = Gravity.CENTER
            setPadding(0, gap, 0, 0)
        }

        val uidView = TextView(context).apply {
            tag = "lock_footer"
            setTextColor(Color.parseColor("#64748B"))
            textSize = 12f
            gravity = Gravity.CENTER
            setPadding(0, gap * 2, 0, 0)
        }

        card.addView(cardHeader)
        card.addView(reenrollNotice)
        card.addView(challengeCaption)
        card.addView(challengeView)
        card.addView(codeInput, LinearLayout.LayoutParams(
            LinearLayout.LayoutParams.MATCH_PARENT,
            LinearLayout.LayoutParams.WRAP_CONTENT
        ))
        card.addView(submitBtn, btnParams)
        card.addView(statusView)

        val cardParams = LinearLayout.LayoutParams(
            LinearLayout.LayoutParams.MATCH_PARENT,
            LinearLayout.LayoutParams.WRAP_CONTENT
        ).apply {
            // Keep comfortable width on large Honor/Android tablets
            val maxW = (460 * density).toInt()
            width = minOf(context.resources.displayMetrics.widthPixels - (pad * 2), maxW)
        }

        container.addView(orgLabel)
        container.addView(titleView)
        container.addView(messageView)
        container.addView(onlineNoticeView)
        container.addView(card, cardParams)
        container.addView(uidView)
        rootScroll.addView(container)

        var tickerRunnable: Runnable? = null
        fun stopTicker() {
            tickerRunnable?.let { mainHandler.removeCallbacks(it) }
            tickerRunnable = null
        }

        fun updateLockoutUi() {
            val rem = OfflineUnlockManager.currentLockoutRemainingSeconds()
            if (rem > 0) {
                codeInput.isEnabled = false
                submitBtn.isEnabled = false
                statusView.setTextColor(Color.parseColor("#FCA5A5"))
                statusView.text = "Too many wrong attempts. Try again in ${rem}s."
                if (tickerRunnable == null) {
                    val r = object : Runnable {
                        override fun run() {
                            val left = OfflineUnlockManager.currentLockoutRemainingSeconds()
                            if (left > 0) {
                                codeInput.isEnabled = false
                                submitBtn.isEnabled = false
                                statusView.setTextColor(Color.parseColor("#FCA5A5"))
                                statusView.text = "Too many wrong attempts. Try again in ${left}s."
                                mainHandler.postDelayed(this, 1000L)
                            } else {
                                tickerRunnable = null
                                codeInput.isEnabled = true
                                submitBtn.isEnabled = true
                                statusView.text = ""
                            }
                        }
                    }
                    tickerRunnable = r
                    mainHandler.postDelayed(r, 1000L)
                }
            } else {
                stopTicker()
                codeInput.isEnabled = true
                submitBtn.isEnabled = true
            }
        }

        rootScroll.addOnAttachStateChangeListener(object : View.OnAttachStateChangeListener {
            override fun onViewAttachedToWindow(v: View) {
                refresh(rootScroll)
                updateLockoutUi()
                if (Store.adminLocked && (!Store.graceLocked || !Store.offlineGraceLockEnabled)) {
                    Thread {
                        val appCtx = context.applicationContext
                        val reachable = Api.canReachServer(appCtx)
                        val shouldFlip = if (reachable) {
                            true
                        } else {
                            !Api.hasNetworkTransport(appCtx)
                        }
                        if (shouldFlip && Store.serverReachable != reachable) {
                            Store.serverReachable = reachable
                            mainHandler.post { refresh(rootScroll) }
                        }
                    }.start()
                }
            }

            override fun onViewDetachedFromWindow(v: View) {
                stopTicker()
            }
        })

        codeInput.setOnEditorActionListener { _, actionId, event ->
            val isDone = actionId == EditorInfo.IME_ACTION_DONE ||
                (event != null && event.keyCode == KeyEvent.KEYCODE_ENTER && event.action == KeyEvent.ACTION_UP)
            if (isDone) {
                submitBtn.performClick()
                true
            } else {
                false
            }
        }

        submitBtn.setOnClickListener {
            if (!OfflineUnlockManager.hasSecret()) {
                refresh(rootScroll)
                return@setOnClickListener
            }
            val code = codeInput.text?.toString().orEmpty()
            submitBtn.isEnabled = false
            statusView.setTextColor(Color.parseColor("#94A3B8"))
            statusView.text = "Verifying..."

            Thread {
                val outcome = OfflineUnlockManager.verifyAndUnlock(context.applicationContext, code)
                mainHandler.post {
                    when (outcome) {
                        is OfflineUnlockManager.UnlockOutcome.Unlocked -> {
                            codeInput.setText("")
                            statusView.setTextColor(Color.parseColor("#86EFAC"))
                            statusView.text = "Unlocked."
                        }
                        is OfflineUnlockManager.UnlockOutcome.ReenrollRequired -> {
                            refresh(rootScroll)
                        }
                        is OfflineUnlockManager.UnlockOutcome.ValidationError -> {
                            statusView.setTextColor(Color.parseColor("#FBBF24"))
                            statusView.text = outcome.message
                            submitBtn.isEnabled = true
                        }
                        is OfflineUnlockManager.UnlockOutcome.OnlineAdminLock -> {
                            statusView.setTextColor(Color.parseColor("#FCA5A5"))
                            statusView.text = outcome.message
                            submitBtn.isEnabled = true
                        }
                        is OfflineUnlockManager.UnlockOutcome.InvalidCode -> {
                            codeInput.setText("")
                            statusView.setTextColor(Color.parseColor("#FCA5A5"))
                            statusView.text = "Incorrect unlock code. ${outcome.attemptsRemaining} attempt(s) remaining."
                            submitBtn.isEnabled = true
                        }
                        is OfflineUnlockManager.UnlockOutcome.LockedOut -> {
                            codeInput.setText("")
                            updateLockoutUi()
                        }
                    }
                }
            }.start()
        }

        refresh(rootScroll)
        return rootScroll
    }

    fun refresh(root: View) {
        val titleView = root.findViewWithTag<TextView>("lock_title") ?: return
        val messageView = root.findViewWithTag<TextView>("lock_msg")
        val onlineNoticeView = root.findViewWithTag<TextView>("online_notice")
        val offlineCard = root.findViewWithTag<LinearLayout>("offline_unlock_card")
        val reenrollNotice = root.findViewWithTag<TextView>("reenroll_notice")
        val challengeCaption = root.findViewWithTag<TextView>("challenge_caption")
        val challengeView = root.findViewWithTag<TextView>("challenge_value")
        val codeInput = root.findViewWithTag<EditText>("unlock_input")
        val submitBtn = root.findViewWithTag<Button>("unlock_btn")
        val uidView = root.findViewWithTag<TextView>("lock_footer")

        val isAdmin = Store.adminLocked
        titleView.text = if (isAdmin) {
            "Device locked by administrator"
        } else {
            "Offline grace lock active"
        }

        messageView?.text = if (isAdmin) {
            Store.lockMessage.ifBlank { "This device has been locked by your administrator" }
        } else {
            Store.graceLockMessage.ifBlank {
                "No server heartbeat received within grace period (${Store.offlineGraceSeconds}s)."
            }
        }

        val uid = Store.deviceUid.ifBlank { "Managed Device" }
        uidView?.text = "Device ID: $uid • Managed by your organization"

        val showOfflineCard = OfflineUnlockManager.isOfflineOrGraceLocked(root.context)
        if (!showOfflineCard) {
            offlineCard?.visibility = View.GONE
            onlineNoticeView?.visibility = View.VISIBLE
            return
        }

        offlineCard?.visibility = View.VISIBLE
        onlineNoticeView?.visibility = View.GONE

        val hasSecret = OfflineUnlockManager.hasSecret()
        if (!hasSecret) {
            reenrollNotice?.visibility = View.VISIBLE
            challengeCaption?.visibility = View.GONE
            challengeView?.visibility = View.GONE
            codeInput?.visibility = View.GONE
            submitBtn?.visibility = View.GONE
        } else {
            reenrollNotice?.visibility = View.GONE
            challengeCaption?.visibility = View.VISIBLE
            challengeView?.visibility = View.VISIBLE
            codeInput?.visibility = View.VISIBLE
            submitBtn?.visibility = View.VISIBLE
            challengeView?.text = OfflineUnlockManager.getOrCreateChallenge()
        }
    }
}
