package com.company.deviceagent

import android.content.Context
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.TextView

object Ui {
    fun dp(c: Context, v: Int) = (v * c.resources.displayMetrics.density).toInt()
    fun root(c: Context) = LinearLayout(c).apply {
        orientation = LinearLayout.VERTICAL
        setPadding(dp(c, 20), dp(c, 40), dp(c, 20), dp(c, 20))
    }
    fun text(c: Context, s: String, size: Float = 16f) = TextView(c).apply {
        text = s; textSize = size; setPadding(0, dp(c, 8), 0, dp(c, 8))
    }
    fun button(c: Context, s: String, onClick: () -> Unit) =
        Button(c).apply { text = s; setOnClickListener { onClick() } }
    fun input(c: Context, h: String, v: String = "") =
        EditText(c).apply { hint = h; setText(v); setSingleLine() }
}
