#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#define WEBVIEW_IMPLEMENTATION
#include <stdio.h>
#include <stdlib.h>
#include <limits.h>
#include <string.h>
#include <sys/time.h>
#include <unistd.h>
#include "php.h"
#include "php_ini.h"
#include "php_webview.h"
#include "webview.h"

/* Debug output is gated behind WEBVIEW_DEBUG=1 in the environment. */
static int wv_debug = 0;

/* Set while webview() is running; guards against using the webview
 * before webview_init() has been called. */
static int wv_running = 0;

/* Private NUL-terminated copies of the arguments passed to webview().
 * struct webview holds plain char* pointers, so it must never reference
 * zval buffers owned by the VM, which die with the function frame. */
static char *url_alloc = NULL;
static char *title_alloc = NULL;
static char *icon_alloc = NULL;
static char *cbFnName = NULL;

char *timerCbFnStr = NULL;
int timer_interval_ms = 0;
long last_timer_call = 0;

/* System tray configuration. webview_tray() may be called before
 * webview() (the tray is then created when the loop starts) or from
 * inside a callback while the loop is running (applied immediately). */
static char *tray_icon_alloc = NULL;
static char **tray_item_labels = NULL;
static char **tray_item_actions = NULL;
static int tray_item_count = 0;
static int tray_item_cap = 0;
static int tray_configured = 0;
static int tray_active = 0;

/* Reentrancy guard for webview_eval(). A JS->PHP script message can arrive
 * while an eval is still pumping the GTK main loop (webview.h spins on
 * w->priv.js_busy); a nested eval would clobber that flag. Nested calls
 * are queued and flushed by the outermost one. */
static char **eval_pending = NULL;
static int eval_pending_len = 0;
static int eval_pending_cap = 0;
static int eval_depth = 0;

void my_cb(struct webview *w, const char *arg);
void timer_cb();
long get_current_time_ms();

// PHP function declarations
PHP_FUNCTION(webview);
PHP_FUNCTION(webview_eval);
PHP_FUNCTION(webview_set_timer);
PHP_FUNCTION(webview_tray);

struct webview wv = {
    .title = "Webview on PHP",
    .url = "data:text/html,%3C%21doctype%20html%3E%3Chtml%3E%3Cbody%3EHello%20World%3C%2Fbody%3E%3C%2Fhtml%3E",
    .width = 800,
    .height = 600,
    .debug = 1,
    .resizable = 1,
    .external_invoke_cb = NULL,
};

/* Serialize every JS evaluation against the shared global `wv`. */
static void php_webview_eval(const char *js) {
  if (!wv_running) {
    php_error_docref(NULL, E_WARNING,
                     "webview_eval(): no webview running (call webview() first)");
    return;
  }
  if (eval_depth > 0) {
    /* Reentrant call: queue it, the outermost call will flush. */
    if (eval_pending_len == eval_pending_cap) {
      eval_pending_cap = eval_pending_cap ? eval_pending_cap * 2 : 8;
      eval_pending = (char **)erealloc(eval_pending,
                                       eval_pending_cap * sizeof(char *));
    }
    eval_pending[eval_pending_len++] = estrdup(js);
    return;
  }
  eval_depth = 1;
  webview_eval(&wv, js);
  while (eval_pending_len > 0) {
    char *next = eval_pending[0];
    eval_pending_len--;
    memmove(eval_pending, eval_pending + 1, eval_pending_len * sizeof(char *));
    webview_eval(&wv, next);
    efree(next);
  }
  eval_depth = 0;
}

/* Append an already estrdup()'ed (label, action) pair to the stored
 * tray item list. */
static void tray_append_item(char *label, char *action) {
  if (tray_item_count == tray_item_cap) {
    tray_item_cap = tray_item_cap ? tray_item_cap * 2 : 8;
    tray_item_labels = (char **)erealloc(tray_item_labels,
                                         tray_item_cap * sizeof(char *));
    tray_item_actions = (char **)erealloc(tray_item_actions,
                                          tray_item_cap * sizeof(char *));
  }
  tray_item_labels[tray_item_count] = label;
  tray_item_actions[tray_item_count] = action;
  tray_item_count++;
}

#if defined(WEBVIEW_GTK) && defined(HAVE_APPINDICATOR)
/* A custom tray item was activated: run its JavaScript through the
 * guarded eval (queued if we are already inside another eval). */
static void tray_js_cb(struct webview *w, const char *action) {
  (void)w;
  php_webview_eval(action);
}

/* (Re)apply the stored tray configuration to the running webview. */
static void tray_apply(void) {
  if (!wv_running || wv.priv.window == NULL) {
    return;
  }
  webview_tray_set_items(&wv, tray_item_labels, tray_item_actions,
                         tray_item_count);
  if (!tray_active) {
    /* Deferred to an idle so the indicator setup runs inside the GTK
     * main loop (see webview_tray_init_async in webview.h). */
    webview_tray_init_async(&wv, tray_icon_alloc);
    tray_active = 1;
  }
}
#endif

PHP_MINIT_FUNCTION(webview)
{
  wv_debug = getenv("WEBVIEW_DEBUG") ? 1 : 0;
  return SUCCESS;
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview, 0, 0, 2)
  ZEND_ARG_INFO(0, url)
  ZEND_ARG_INFO(0, callback)
  ZEND_ARG_INFO(0, title)
  ZEND_ARG_INFO(0, icon)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO(arginfo_webview_eval, 0)
  ZEND_ARG_INFO(0, script)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO(arginfo_webview_set_timer, 0)
  ZEND_ARG_INFO(0, callback)
  ZEND_ARG_INFO(0, interval_ms)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO(arginfo_webview_tray, 0)
  ZEND_ARG_INFO(0, icon)
  ZEND_ARG_INFO(0, items)
ZEND_END_ARG_INFO()

static zend_function_entry webview_functions[] = {
    PHP_FE(webview, arginfo_webview)
    PHP_FE(webview_eval, arginfo_webview_eval)
    PHP_FE(webview_set_timer, arginfo_webview_set_timer)
    PHP_FE(webview_tray, arginfo_webview_tray)
    PHP_FE_END
};

zend_module_entry webview_module_entry = {
#if ZEND_MODULE_API_NO >= 20010901
    STANDARD_MODULE_HEADER,
#endif
    PHP_WEBVIEW_EXTNAME,
    webview_functions,
    PHP_MINIT(webview),
    NULL,
    NULL,
    NULL,
    NULL,
#if ZEND_MODULE_API_NO >= 20010901
    PHP_WEBVIEW_VERSION,
#endif
    STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_WEBVIEW
ZEND_GET_MODULE(webview)
#endif

PHP_FUNCTION(webview)
{
#if PHP_MAJOR_VERSION >= 7
  char *url = NULL;
  size_t url_len = 0;
  char *cb = NULL;
  size_t cb_len = 0;
  char *title = NULL;
  size_t title_len = 0;
  char *icon = NULL;
  size_t icon_len = 0;

  /* NOTE: the legacy zend_parse_parameters() "s" path is broken in some
   * PHP 7.4 builds (heap corruption / segfault); use the modern macro
   * API, which core extensions use and which is verified working here. */
  ZEND_PARSE_PARAMETERS_START(2, 4)
    Z_PARAM_STRING(url, url_len)
    Z_PARAM_STRING(cb, cb_len)
    Z_PARAM_OPTIONAL
    Z_PARAM_STRING(title, title_len)
    Z_PARAM_STRING(icon, icon_len)
  ZEND_PARSE_PARAMETERS_END();
#else
  zval *urlStr = NULL;
  zval *cbStr = NULL;
  zval *titleStr = NULL;
  zval *iconStr = NULL;
  char *url = NULL;
  char *cb = NULL;
  char *title = NULL;
  char *icon = NULL;

  if (zend_parse_parameters(ZEND_NUM_ARGS() TSRMLS_CC, "zz|zz",
        &urlStr, &cbStr, &titleStr, &iconStr) == FAILURE) {
    return; /* zend_parse_parameters already reported the error */
  }
  if (Z_TYPE_P(urlStr) != IS_STRING || Z_TYPE_P(cbStr) != IS_STRING
      || (titleStr != NULL && Z_TYPE_P(titleStr) != IS_STRING)
      || (iconStr != NULL && Z_TYPE_P(iconStr) != IS_STRING)) {
    php_error_docref(NULL, E_WARNING,
                     "webview() expects string arguments "
                     "(url, callback[, title[, icon]])");
    RETURN_FALSE;
  }
  url = Z_STRVAL_P(urlStr);
  cb = Z_STRVAL_P(cbStr);
  if (titleStr != NULL) {
    title = Z_STRVAL_P(titleStr);
  }
  if (iconStr != NULL) {
    icon = Z_STRVAL_P(iconStr);
  }
#endif

  /* Keep private copies: wv.url / wv.title are plain pointers and must
   * not reference zval buffers owned by the VM. */
  if (url_alloc != NULL) {
    efree(url_alloc);
  }
  url_alloc = estrdup(url);
  wv.url = url_alloc;

  if (title != NULL) {
    if (title_alloc != NULL) {
      efree(title_alloc);
    }
    title_alloc = estrdup(title);
    wv.title = title_alloc;
  }

  /* Optional window icon (path to a PNG/SVG file); NULL keeps the
   * default. The GTK backend loads it in webview_init(). */
  if (icon != NULL) {
    if (icon_alloc != NULL) {
      efree(icon_alloc);
    }
    icon_alloc = estrdup(icon);
    wv.icon = icon_alloc;
  }

  if (cbFnName != NULL) {
    efree(cbFnName);
  }
  cbFnName = estrdup(cb);

  /* Set the callback function for JavaScript-to-PHP communication */
  wv.external_invoke_cb = my_cb;

#if defined(WEBVIEW_GTK) && defined(HAVE_APPINDICATOR)
  /* Route custom tray menu item activations through the PHP eval guard */
  wv.tray_item_cb = tray_js_cb;
#endif

  int blocking = 1;

  /* Create webview window using the provided options */
  if (webview_init(&wv) != 0) {
    php_error_docref(NULL, E_WARNING,
                     "webview(): failed to initialize the webview "
                     "(is a display available?)");
    RETURN_FALSE;
  }
  wv_running = 1;

#if defined(WEBVIEW_GTK) && defined(HAVE_APPINDICATOR)
  /* Create the system tray menu if webview_tray() was called earlier */
  if (tray_configured) {
    tray_apply();
  }
#endif

  // To change window title
  //webview_set_title(&wv, "New title");

  // Main app loop, can be either blocking or non-blocking
  //Exit Control: It returns non-zero to exit the loop
  while (webview_loop(&wv, blocking) == 0) {
    // Call timer callback during each loop iteration
    timer_cb();
  }
  wv_running = 0;
  // Destroy webview window, often exits the app
  webview_exit(&wv);
  // To terminate the webview main loop:
  webview_terminate(&wv);
  // To print logs to stderr, MacOS Console or DebugView
  //webview_debug("exited: %d\n", 1);
}

PHP_FUNCTION(webview_eval)
{
#if PHP_MAJOR_VERSION >= 7
  char *script = NULL;
  size_t script_len = 0;

  ZEND_PARSE_PARAMETERS_START(1, 1)
    Z_PARAM_STRING(script, script_len)
  ZEND_PARSE_PARAMETERS_END();
#else
  zval *scr = NULL;
  char *script = NULL;

  if (zend_parse_parameters(ZEND_NUM_ARGS() TSRMLS_CC, "z",
        &scr) == FAILURE) {
    return; /* zend_parse_parameters already reported the error */
  }
  if (Z_TYPE_P(scr) != IS_STRING) {
    php_error_docref(NULL, E_WARNING,
                     "webview_eval() expects a string argument");
    RETURN_FALSE;
  }
  script = Z_STRVAL_P(scr);
#endif

  php_webview_eval(script);
}

void my_cb(struct webview *w, const char *arg) {
  if (wv_debug) {
    fprintf(stderr, "[DEBUG] my_cb called with arg: %s\n", arg);
  }

  zval p1;
#if PHP_MAJOR_VERSION >= 7
  ZVAL_STRING(&p1, arg);
#else
  INIT_ZVAL(p1);
  ZVAL_STRING(&p1, arg, 1);
#endif
  zval retval;
  zval function_name;
#if PHP_MAJOR_VERSION >= 7
  ZVAL_STRING(&function_name, cbFnName);
#else
  INIT_ZVAL(function_name);
  ZVAL_STRING(&function_name, cbFnName, 1);
#endif

#if PHP_MAJOR_VERSION >= 7
  zval params[1];
  ZVAL_COPY(&params[0], &p1);
  if (call_user_function(CG(function_table), NULL, // no object
        &function_name, &retval, 1,
        params TSRMLS_CC) == SUCCESS) {
#else
  zval **params;
  zval *param_array[1];
  param_array[0] = &p1;
  params = param_array;
  if (call_user_function(CG(function_table), NULL, // no object
        &function_name, &retval, 1,
        params TSRMLS_CC) == SUCCESS) {
#endif
      //printf("Success returning from PHP\n");
      // If the PHP callback returned a string, execute it as JavaScript
      if (Z_TYPE_P(&retval) == IS_STRING) {
        size_t cstrlen = Z_STRLEN_P(&retval);
        if (cstrlen) {
          // Copy into a private buffer: writing to Z_STRVAL_P in place
          // would corrupt the PHP string (segfault on interned strings).
          char *cstr = estrndup(Z_STRVAL_P(&retval), cstrlen);
          if (cstr) {
            php_webview_eval(cstr);
            efree(cstr);
          }
        }
      }
      zval_dtor(&retval);
  }

  // free the zvals
  zval_dtor(&function_name);
#if PHP_MAJOR_VERSION >= 7
  zval_dtor(&params[0]);
#endif
  zval_dtor(&p1);
}

// Get current time in milliseconds
long get_current_time_ms() {
  struct timeval tv;
  gettimeofday(&tv, NULL);
  return (tv.tv_sec * 1000) + (tv.tv_usec / 1000);
}

// Timer callback function
void timer_cb() {
  if (timerCbFnStr == NULL || timer_interval_ms <= 0) {
    return;
  }

  long current_time = get_current_time_ms();
  if (current_time - last_timer_call >= timer_interval_ms) {
    if (wv_debug) {
      fprintf(stderr, "[DEBUG] Timer callback triggered (interval: %dms), calling: %s\n",
              timer_interval_ms, timerCbFnStr);
    }

    zval retval;
    zval function_name;

#if PHP_MAJOR_VERSION >= 7
    ZVAL_STRING(&function_name, timerCbFnStr);
#else
    INIT_ZVAL(function_name);
    ZVAL_STRING(&function_name, timerCbFnStr, 1);
#endif

#if PHP_MAJOR_VERSION >= 7
    // Call the PHP timer callback function with no arguments
    if (call_user_function(CG(function_table), NULL,
          &function_name, &retval, 0, NULL TSRMLS_CC) == SUCCESS) {
#else
    // For PHP 5.6, need to initialize retval
    INIT_ZVAL(retval);
    if (call_user_function(CG(function_table), NULL,
          &function_name, &retval, 0, NULL TSRMLS_CC) == SUCCESS) {
#endif

      if (wv_debug) {
        fprintf(stderr, "[DEBUG] Timer callback executed successfully\n");
      }

      // If the callback returns a string, execute it as JavaScript
      if (Z_TYPE_P(&retval) == IS_STRING) {
        size_t cstrlen = Z_STRLEN_P(&retval);
        if (cstrlen) {
          // Copy into a private buffer: writing to Z_STRVAL_P in place
          // would corrupt the PHP string (segfault on interned strings).
          char *cstr = estrndup(Z_STRVAL_P(&retval), cstrlen);
          if (cstr) {
            if (wv_debug) {
              fprintf(stderr, "[DEBUG] Timer callback returned JavaScript: %s\n", cstr);
            }
            php_webview_eval(cstr);
            efree(cstr);
          }
        }
      }
      zval_dtor(&retval);
    } else if (wv_debug) {
      fprintf(stderr, "[DEBUG] Failed to call timer callback function: %s\n", timerCbFnStr);
    }

    zval_dtor(&function_name);
    last_timer_call = current_time;
  }
}

// PHP function to set up a timer callback
PHP_FUNCTION(webview_set_timer)
{
#if PHP_MAJOR_VERSION >= 7
  char *callback = NULL;
  size_t callback_len = 0;
  zend_long interval = 0;

  ZEND_PARSE_PARAMETERS_START(2, 2)
    Z_PARAM_STRING(callback, callback_len)
    Z_PARAM_LONG(interval)
  ZEND_PARSE_PARAMETERS_END();
#else
  zval *callbackStr = NULL;
  long interval = 0;
  char *callback = NULL;

  if (zend_parse_parameters(ZEND_NUM_ARGS() TSRMLS_CC, "zl",
        &callbackStr, &interval) == FAILURE) {
    RETURN_FALSE; /* zend_parse_parameters already reported the error */
  }
  if (Z_TYPE_P(callbackStr) != IS_STRING) {
    php_error_docref(NULL, E_WARNING,
                     "webview_set_timer(): callback must be a string");
    RETURN_FALSE;
  }
  callback = Z_STRVAL_P(callbackStr);
#endif

  if (interval <= 0) {
    php_error_docref(NULL, E_WARNING,
                     "webview_set_timer(): interval must be > 0, %ld given",
                     (long)interval);
    RETURN_FALSE;
  }

  // Free previous timer callback string if it exists
  if (timerCbFnStr != NULL) {
    efree(timerCbFnStr);
  }

  // Copy the callback function name
  timerCbFnStr = estrdup(callback);
  timer_interval_ms = (int)interval;
  last_timer_call = get_current_time_ms();

  if (wv_debug) {
    fprintf(stderr, "[DEBUG] Timer callback set: function=%s, interval=%dms\n",
            timerCbFnStr, timer_interval_ms);
  }

  RETURN_TRUE;
}

// PHP function to set up the system tray menu (GTK backend, requires
// libayatana-appindicator3 at build time).
//
//   webview_tray(?string $icon, array $items)
//
// $icon  : path to the tray icon (PNG/SVG); null falls back to the
//          window icon, then to a default themed icon.
// $items : associative array of label => javascript; each menu entry,
//          when clicked, evaluates its JavaScript in the page.
//
// The menu always ends with the built-in "Show / Hide window" and
// "Quit" entries. While the tray is active, closing the window hides
// it to the tray instead of quitting.
PHP_FUNCTION(webview_tray)
{
#if PHP_MAJOR_VERSION >= 7
  zval *icon_zval = NULL;
  zval *items_zval = NULL;

  ZEND_PARSE_PARAMETERS_START(0, 2)
    Z_PARAM_OPTIONAL
    Z_PARAM_ZVAL(icon_zval)
    Z_PARAM_ZVAL(items_zval)
  ZEND_PARSE_PARAMETERS_END();

  if (icon_zval != NULL) {
    if (Z_TYPE_P(icon_zval) == IS_STRING) {
      if (tray_icon_alloc != NULL) {
        efree(tray_icon_alloc);
      }
      tray_icon_alloc = estrdup(Z_STRVAL_P(icon_zval));
    } else if (Z_TYPE_P(icon_zval) != IS_NULL) {
      php_error_docref(NULL, E_WARNING,
                       "webview_tray(): icon must be a string or null");
      RETURN_FALSE;
    }
  }

  if (items_zval != NULL) {
    if (Z_TYPE_P(items_zval) != IS_ARRAY) {
      php_error_docref(NULL, E_WARNING,
                       "webview_tray(): items must be an array "
                       "(label => javascript)");
      RETURN_FALSE;
    }
    {
      zend_array *arr = Z_ARRVAL_P(items_zval);
      zend_string *skey;
      zend_ulong idx;
      zval *data;
      /* Replace any previously stored items. */
      int i;
      for (i = 0; i < tray_item_count; i++) {
        efree(tray_item_labels[i]);
        efree(tray_item_actions[i]);
      }
      tray_item_count = 0;
      ZEND_HASH_FOREACH_KEY_VAL(arr, idx, skey, data) {
        char *label;
        char *action;
        if (skey != NULL) {
          label = estrndup(ZSTR_VAL(skey), ZSTR_LEN(skey));
        } else {
          label = emalloc(32);
          snprintf(label, 32, "%lu", (unsigned long)idx);
        }
        if (Z_TYPE_P(data) == IS_STRING) {
          action = estrdup(Z_STRVAL_P(data));
        } else {
          zval tmp;
          ZVAL_DUP(&tmp, data);
          convert_to_string(&tmp);
          action = estrdup(Z_STRVAL_P(&tmp));
          zval_ptr_dtor(&tmp);
        }
        tray_append_item(label, action);
      } ZEND_HASH_FOREACH_END();
    }
  }
#else
  zval *iconStr = NULL;
  zval *itemsStr = NULL;

  if (zend_parse_parameters(ZEND_NUM_ARGS() TSRMLS_CC, "|zz",
        &iconStr, &itemsStr) == FAILURE) {
    return; /* zend_parse_parameters already reported the error */
  }

  if (iconStr != NULL) {
    if (Z_TYPE_P(iconStr) == IS_STRING) {
      if (tray_icon_alloc != NULL) {
        efree(tray_icon_alloc);
      }
      tray_icon_alloc = estrdup(Z_STRVAL_P(iconStr));
    } else if (Z_TYPE_P(iconStr) != IS_NULL) {
      php_error_docref(NULL, E_WARNING,
                       "webview_tray(): icon must be a string or null");
      RETURN_FALSE;
    }
  }

  if (itemsStr != NULL) {
    if (Z_TYPE_P(itemsStr) != IS_ARRAY) {
      php_error_docref(NULL, E_WARNING,
                       "webview_tray(): items must be an array "
                       "(label => javascript)");
      RETURN_FALSE;
    }
    {
      HashTable *ht = Z_ARRVAL_P(itemsStr);
      HashPosition pos;
      zval **data;
      int i;
      for (i = 0; i < tray_item_count; i++) {
        efree(tray_item_labels[i]);
        efree(tray_item_actions[i]);
      }
      tray_item_count = 0;
      for (zend_hash_internal_pointer_reset_ex(ht, &pos);
           zend_hash_get_current_data_ex(ht, (void **)&data, &pos) == SUCCESS;
           zend_hash_move_forward_ex(ht, &pos)) {
        char *key;
        uint key_len;
        ulong idx;
        int ktype = zend_hash_get_current_key_ex(ht, &key, &key_len, &idx,
                                                 0, &pos);
        char *label;
        char *action;
        zval tmp;
        if (ktype == HASH_KEY_IS_STRING) {
          label = estrndup(key, key_len - 1);
        } else {
          label = emalloc(32);
          snprintf(label, 32, "%lu", idx);
        }
        ZVAL_ZVAL(&tmp, *data, 1, 0);
        convert_to_string(&tmp);
        action = estrdup(Z_STRVAL(&tmp));
        zval_dtor(&tmp);
        tray_append_item(label, action);
      }
    }
  }
#endif

  if (tray_icon_alloc != NULL && access(tray_icon_alloc, R_OK) != 0) {
    php_error_docref(NULL, E_WARNING,
                     "webview_tray(): tray icon not found or unreadable: %s "
                     "(the tray host will show a placeholder icon)",
                     tray_icon_alloc);
  }

  tray_configured = 1;

#if defined(WEBVIEW_GTK) && defined(HAVE_APPINDICATOR)
  if (wv_running) {
    /* Called while the loop is running (e.g. from a JS callback):
     * create/update the tray menu right away. */
    tray_apply();
  }
#else
  php_error_docref(NULL, E_WARNING,
                   "webview_tray(): system tray support was not compiled "
                   "in (libayatana-appindicator3 not found at build time)");
#endif

  RETURN_TRUE;
}
