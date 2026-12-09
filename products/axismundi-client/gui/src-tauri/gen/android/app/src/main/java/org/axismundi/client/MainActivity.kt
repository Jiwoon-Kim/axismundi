package org.axismundi.client

import android.os.Bundle
import androidx.activity.enableEdgeToEdge

class MainActivity : TauriActivity() {
  private external fun initTlsVerifier(context: android.content.Context)

  override fun onCreate(savedInstanceState: Bundle?) {
    System.loadLibrary("gui_lib")
    initTlsVerifier(applicationContext)
    enableEdgeToEdge()
    super.onCreate(savedInstanceState)
  }
}
