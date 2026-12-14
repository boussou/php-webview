# Cross Platform WebView extension for PHP-ians

This WebView extension for PHP is built upon [WebView for C and Go](https://github.com/zserge/webview) written by Serge Zaitsev.

# Why WebView for PHP

PHP has always been a server side HTML preprocessor language.  Since it has a huge deployment base and developer base, it makes sense to make it available on the Front-end to build rich and responsive desktop applications.  This repository is first step towards this.

# How it works

This repository makes WebView available as a PHP extension.  There are two functions provided by the extension: `webview()` and `webview_eval()`.

Giving below is the PHP code of `examples/main.php` which makes the API self-explanatory:

```php
<?php

function cb_from_webview($arg) {
  webview_eval("document.write('<div id=d1>First script run from PHP</div>')");
  echo "In PHP:", $arg, "\n";
  return "document.body.innerHTML += 'Second script run from PHP';";
}

webview("file://" . __DIR__ . "/index.html", "cb_from_webview");

?>
```

`cb_from_webview()` is passed as second parameter to `webview()` function, which opens the URL specified in the first parameter. Whenever the script (JS) in the HTML page (index.html) calls `window.external.invoke(arg)`, the PHP callback function (`cb_from_webview()`) is invoked with the argument.

The callback function can choose to call `webview_eval()` as shown above.  Whatever string returned by this function is run as script.  If empty string is returned, it is not evaluated.

The callback function acts as a bridge between Javascript and PHP and may be called using JSON string as argument and may indicate the context of call (such as onload, onclick etc.) and corresponding data for the request or callback.

### Window title and icon

`webview()` accepts two optional extra parameters after the callback:

```php
webview($url, "cb_from_webview", "My App", "/path/to/icon.png");
//      url      callback          title        icon (optional)
```

- 3rd parameter: window title (default: "Webview on PHP").
- 4th parameter: path to an image file (PNG, SVG, ...) used as the window icon
  (title bar / taskbar). On Linux the GTK backend loads it with GDK-Pixbuf;
  on the other platforms the parameter is currently ignored. If the file is
  missing or unreadable, the window simply opens without a custom icon.

### System tray menu (Linux)

The extension can show a system tray (systray) icon with a popup menu,
built on [libayatana-appindicator3](https://github.com/AyatanaIndicators/libayatana-appindicator)
(StatusNotifierItem — the protocol used by the XFCE, KDE and GNOME
notification areas). The library is auto-detected at build time via
pkg-config; on Debian/Ubuntu install the `libayatana-appindicator3-0.1`
dev package and rebuild to enable it. Without it, `webview_tray()`
simply emits a warning.

The desktop must also run a StatusNotifier host for the icon to appear:
KDE and GNOME (with the AppIndicator extension) provide one; XFCE needs
the "Status Notifier" panel plugin (e.g. the `xfce4-statusnotifier-plugin`
package on Debian/Ubuntu, or build it from
https://gitlab.xfce.org/panel-plugins/xfce4-statusnotifier-plugin with
`./autogen.sh && ./configure --prefix=/usr --enable-maintainer-mode &&
make && sudo make install`, then add it via Panel Preferences → Items).

```php
webview_tray("/path/to/tray-icon.png", [
  "Reload page" => "location.reload();",
  "Inject HTML" => "document.body.innerHTML += '<b>hi</b>';",
]);

webview("file://" . __DIR__ . "/index.html", "cb_from_webview");
```

`webview_tray(?string $icon, array $items)`:

- `$icon`: path to the tray icon (PNG/SVG). `null` falls back to the
  window icon (4th parameter of `webview()`), then to a default themed icon.
- `$items`: associative array `label => javascript`; clicking a menu
  entry evaluates its JavaScript in the page.
- The menu always ends with the built-in **Show / Hide window** and
  **Quit** entries.
- **Left-clicking the tray icon** toggles the window (show/hide);
  right-clicking (or the menu) still opens the menu.
- While the tray is active, closing the window hides it to the tray
  instead of quitting the application.
- `webview_tray()` may be called before `webview()` or from inside a
  callback while the loop is running; the menu is then updated live.
  Calling it again replaces the custom items.

See [examples/tray_menu.php](examples/tray_menu.php) for a complete example.

### Troubleshooting: startup segfault with a broken accessibility bus

If the app segfaults right after startup and the console shows

    atspi-WARNING: Couldn't register with accessibility bus: Did not receive a reply.

then the session's AT-SPI accessibility registry is unresponsive and the
ATK bridge (used by GTK/WebKit) crashes the process. Work around it by
disabling the bridge:

    NO_AT_BRIDGE=1 php74 -dextension=modules/webview.so -f examples/main.php

The proper fix is to restart the session's accessibility bus
(kill the wedged helpers with `pkill -f at-spi` — D-Bus re-activates
them on next use — or log out and back in).

# Usage

The procedure to build the extension differs from OS to OS.

## Mac OS

Ensure PHP 5.6+ or 7+ is installed. Clone this repository, make it current folder and run following commands:

```sh
phpize
./configure CFLAGS="-DWEBVIEW_COCOA=1 -framework WebKit"
make
```

Once the `.so` file is successfully built, you can invoke the sample by using the following command:

`php -dextension=modules/webview.so examples/main.php`

## Windows

Building on Windows is a bit tricky. First download [PHP CLI](https://windows.php.net/downloads/releases/php-7.3.2-nts-Win32-VC15-x64.zip) corresponding to your system architecture (x86/x64) and Visual Studio version. Unzip to say `c:\php7.3.2`, Open Visual Studio command prompt, change directory to this folder.  Clone this repository under ext folder.

Download [php-sdk](https://github.com/Microsoft/php-sdk-binary-tools) and unzip into different folder (say `c:\php-sdk`).  On the command prompt, add path with `path=%path%;c:\php-sdk\bin;c:\php-sdk\msys2\usr\bin`.

Run `buildconf.bat`, `configure --disable-all --enable-cli --enable-webview`.  Verify if configure will build `webview` as shared library.  Then run `nmake`.  This will build `php_webview.dll` into the corresponding folder such as `x64\Release_TS`.

To run the example, cd to the folder such as `x64\Release_TS`, run `php -dextension=php_webview.dll c:\php7.3.2\ext\php_webview\examples\main.php`

## Linux

The procedure to build on Linux is almost same as of MacOS except following commands (Tested with PHP 5.6 and 7.2 on Linux Mint 19).  Before running, ensure `pkg-config`, `gtk+-3.0` and `webkit2gtk-4.0` are installed using `apt`. Optionally install `libayatana-appindicator3-0.1` (dev package) to enable the system tray menu — see the "System tray menu (Linux)" section above.

```sh
phpize
./configure CFLAGS="-DWEBVIEW_GTK=1 `pkg-config --cflags --libs gtk+-3.0 webkit2gtk-4.0`"
make
```

Once the `.so` file is successfully built, you can invoke the sample by using the following command:

```sh
php -dextension=modules/webview.so -f examples/main.php 
php -dextension=modules/webview.so -f examples/main_with_timer.php 
```

currently on arch it is php74:
```sh
php74 -dextension=modules/webview.so -f examples/main.php 
php74 -dextension=modules/webview.so -f examples/main_with_timer.php 
```

To try the system tray example instead:

```sh
php74 -dextension=modules/webview.so examples/tray_menu.php
```

The tray icon should appear in your desktop's notification area.



# Screenshot

![](ss_php_1.png?raw=true) ![](ss_php_2.png?raw=true)
