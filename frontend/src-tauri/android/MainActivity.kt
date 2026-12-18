// Copié dans le projet Android généré par scripts/android-post-init.mjs. Ne pas modifier la copie.
package com.orbitale.conventionist

import android.graphics.Color
import android.os.Bundle
import android.view.View
import androidx.activity.SystemBarStyle
import androidx.activity.enableEdgeToEdge
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat

class MainActivity : TauriActivity() {
  override fun onCreate(savedInstanceState: Bundle?) {
    // Barres sombres au démarrage ; `DevicePlugin.bars` suit ensuite le thème de l'interface.
    val bars = SystemBarStyle.dark(Color.TRANSPARENT)
    enableEdgeToEdge(bars, bars)
    super.onCreate(savedInstanceState)

    // Depuis Android 15, une application occupe tout l'écran, barres et encoche comprises. La vue web
    // est réduite à la zone sûre, clavier virtuel déduit : le champ en cours de saisie reste visible
    // et le site n'a rien à savoir de l'appareil.
    val content = findViewById<View>(android.R.id.content)
    content.setBackgroundColor(Color.rgb(0x16, 0x16, 0x16))
    ViewCompat.setOnApplyWindowInsetsListener(content) { view, insets ->
      val safe = insets.getInsets(
        WindowInsetsCompat.Type.systemBars() or
          WindowInsetsCompat.Type.displayCutout() or
          WindowInsetsCompat.Type.ime()
      )
      view.setPadding(safe.left, safe.top, safe.right, safe.bottom)
      WindowInsetsCompat.CONSUMED
    }
  }
}
