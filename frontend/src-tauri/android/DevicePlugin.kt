// Copié dans le projet Android généré par scripts/android-post-init.mjs. Ne pas modifier la copie.
package com.orbitale.conventionist

import android.app.Activity
import android.content.ClipData
import android.content.Context
import android.content.Intent
import android.graphics.Color
import android.print.PrintAttributes
import android.print.PrintManager
import android.util.Base64
import android.view.View
import android.webkit.WebView
import androidx.core.content.FileProvider
import androidx.core.view.WindowCompat
import app.tauri.annotation.Command
import app.tauri.annotation.InvokeArg
import app.tauri.annotation.TauriPlugin
import app.tauri.plugin.Invoke
import app.tauri.plugin.JSObject
import app.tauri.plugin.Plugin
import java.io.File

@InvokeArg
class ShareArgs {
  lateinit var fileName: String
  lateinit var mimeType: String
  lateinit var dataBase64: String
}

@InvokeArg
class PrintArgs {
  lateinit var title: String
}

@InvokeArg
class BarsArgs {
  var dark: Boolean = true
}

/**
 * Feuille de partage, impression (FS MOB-05, PROG-11) et couleur des barres du système. Appelé par `src/device.rs` seulement :
 * aucune permission n'est donnée à la vue web.
 */
@TauriPlugin
class DevicePlugin(private val activity: Activity) : Plugin(activity) {
  private var webView: WebView? = null

  private val sharedFolder: File
    get() = File(activity.cacheDir, "shared")

  override fun load(webView: WebView) {
    this.webView = webView
    // Les fichiers partagés contiennent des données personnelles : ils ne survivent pas au
    // redémarrage de l'application (celle qui les reçoit les a lus depuis longtemps).
    sharedFolder.deleteRecursively()
  }

  @Command
  fun share(invoke: Invoke) {
    try {
      val args = invoke.parseArgs(ShareArgs::class.java)
      val folder = File(sharedFolder, System.nanoTime().toString()).apply { mkdirs() }
      // Nom déjà assaini côté Rust ; `File(…).name` interdit en plus tout séparateur.
      val file = File(folder, File(args.fileName).name)
      file.writeBytes(Base64.decode(args.dataBase64, Base64.DEFAULT))
      val uri = FileProvider.getUriForFile(activity, "${activity.packageName}.fileprovider", file)
      val send = Intent(Intent.ACTION_SEND).apply {
        type = args.mimeType
        putExtra(Intent.EXTRA_STREAM, uri)
        clipData = ClipData.newUri(activity.contentResolver, file.name, uri)
        addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
      }
      activity.startActivity(Intent.createChooser(send, file.name))
      invoke.resolve(JSObject())
    } catch (error: Exception) {
      invoke.reject(error.message ?: "share failed")
    }
  }

  @Command
  fun bars(invoke: Invoke) {
    val dark = invoke.parseArgs(BarsArgs::class.java).dark
    activity.runOnUiThread {
      // Couleurs de l'en-tête de Carbon ; le fond est celui des marges posées par MainActivity.
      activity.findViewById<View>(android.R.id.content)
        .setBackgroundColor(if (dark) Color.rgb(0x16, 0x16, 0x16) else Color.WHITE)
      WindowCompat.getInsetsController(activity.window, activity.window.decorView).apply {
        isAppearanceLightStatusBars = !dark
        isAppearanceLightNavigationBars = !dark
      }
      invoke.resolve(JSObject())
    }
  }

  @Command
  fun print(invoke: Invoke) {
    val args = invoke.parseArgs(PrintArgs::class.java)
    activity.runOnUiThread {
      try {
        val view = webView ?: throw IllegalStateException("no web view")
        val manager = activity.getSystemService(Context.PRINT_SERVICE) as PrintManager
        val title = args.title.ifBlank { "Conventionist" }
        manager.print(title, view.createPrintDocumentAdapter(title), PrintAttributes.Builder().build())
        invoke.resolve(JSObject())
      } catch (error: Exception) {
        invoke.reject(error.message ?: "print failed")
      }
    }
  }
}
