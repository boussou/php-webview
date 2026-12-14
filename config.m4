PHP_ARG_ENABLE(webview, whether to enable
WebView support,
[ --enable-webview   Enable WebView support])
if test "$PHP_WEBVIEW" = "yes"; then
  AC_DEFINE(HAVE_WEBVIEW, 1, [Whether you have WebView])

  dnl System tray menu support for the GTK backend: ayatana-appindicator3
  dnl (StatusNotifierItem). Detected automatically via pkg-config; when
  dnl the library is missing, webview_tray() simply warns at runtime.
  dnl NOTE: $PKG_CONFIG may be unset in the generated configure script,
  dnl so fall back to "pkg-config" from PATH.
  AC_PATH_PROG([PKG_CONFIG], [pkg-config], [no])
  AC_MSG_CHECKING([for ayatana-appindicator3 (systray menu support)])
  if test "$PKG_CONFIG" != "no" && $PKG_CONFIG --exists ayatana-appindicator3-0.1 2>/dev/null; then
    AC_MSG_RESULT([yes])
    AC_DEFINE([HAVE_APPINDICATOR], [1],
              [Define to 1 if libayatana-appindicator3 is available])
    WV_TRAY_CFLAGS=`$PKG_CONFIG --cflags ayatana-appindicator3-0.1 2>/dev/null`
    WV_TRAY_LIBS=`$PKG_CONFIG --libs ayatana-appindicator3-0.1 2>/dev/null`
    CFLAGS="$CFLAGS $WV_TRAY_CFLAGS"
    LDFLAGS="$LDFLAGS $WV_TRAY_LIBS"
  else
    AC_MSG_RESULT([no (webview_tray() will be unavailable)])
  fi

  PHP_NEW_EXTENSION(webview, webview.c, $ext_shared)
fi
