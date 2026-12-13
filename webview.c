#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#define WEBVIEW_IMPLEMENTATION
#include <stdio.h>
#include <limits.h>
#include <string.h>
#include <sys/time.h>
#include "php.h"
#include "php_ini.h"
#include "php_webview.h"
#include "webview.h"

const int pass_rest_by_reference = 0;

zval *cbFnStr;
char *timerCbFnStr = NULL;
int timer_interval_ms = 0;
long last_timer_call = 0;

void my_cb(struct webview *w, const char *arg);
void timer_cb();
long get_current_time_ms();

// PHP function declarations
PHP_FUNCTION(webview_set_timer);
struct webview wv = {
    .title = "Webview on PHP",
    .url = "data:text/html,%3C%21doctype%20html%3E%3Chtml%3E%3Cbody%3EHello%20World%3C%2Fbody%3E%3C%2Fhtml%3E",
    .width = 800,
    .height = 600,
    .debug = 1,
    .resizable = 1,
    .external_invoke_cb = NULL,
};

ZEND_BEGIN_ARG_INFO_EX(NoArgByReference1, pass_rest_by_reference, 0, 2)
   ZEND_ARG_PASS_INFO(0)
   ZEND_ARG_PASS_INFO(0)
   ZEND_ARG_PASS_INFO(0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_INFO(NoArgByReference2, pass_rest_by_reference)
   ZEND_ARG_PASS_INFO(0)
ZEND_END_ARG_INFO()

static zend_function_entry webview_functions[] = {
    PHP_FE(webview, NoArgByReference1)
    PHP_FE(webview_eval, NoArgByReference2)
    PHP_FE(webview_set_timer, NoArgByReference2)
    PHP_FE_END
};

zend_module_entry webview_module_entry = {
#if ZEND_MODULE_API_NO >= 20010901
    STANDARD_MODULE_HEADER,
#endif
    PHP_WEBVIEW_EXTNAME,
    webview_functions,
    NULL,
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
  zval *urlStr = NULL;
  zval *titleStr = NULL;
  if (zend_parse_parameters(ZEND_NUM_ARGS() TSRMLS_CC, "zz|z", &urlStr, &cbFnStr, &titleStr) == FAILURE) {
    printf("Failed\n");
    return;
  }
  wv.url = Z_STRVAL_P(urlStr);
  
  // Set custom title if provided, otherwise use default
  if (titleStr != NULL && Z_TYPE_P(titleStr) == IS_STRING) {
    wv.title = Z_STRVAL_P(titleStr);
  }
  
  // Set the callback function for JavaScript-to-PHP communication
  wv.external_invoke_cb = my_cb;
  
  int blocking = 1;
  
  // Create webview window using the provided options
  webview_init(&wv);
  
  // To change window title
  //webview_set_title(&wv, "New title");

  // Main app loop, can be either blocking or non-blocking
  //Exit Control: It returns non-zero to exit the loop
  while (webview_loop(&wv, blocking) == 0) {
    // Call timer callback during each loop iteration
    timer_cb();
  }
  // Destroy webview window, often exits the app
  webview_exit(&wv);
  // To terminate the webview main loop:
  webview_terminate(&wv);
  // To print logs to stderr, MacOS Console or DebugView
  //webview_debug("exited: %d\n", 1);
  //RETURN_STRING("Hello World", 1);
}

PHP_FUNCTION(webview_eval)
{

  zval *scr = NULL;
  if (zend_parse_parameters(ZEND_NUM_ARGS() TSRMLS_CC, "z",
        &scr) == FAILURE) {
    printf("Failed\n");
    return;
  }
  webview_eval(&wv, Z_STRVAL_P(scr));

}

void my_cb(struct webview *w, const char *arg) {
  printf("[DEBUG] my_cb called with arg: %s\n", arg);
  //char msg[1000];
  //printf("Hello: %s\n", arg);
  //snprintf(msg, sizeof(msg), "alert('%s')", arg);

  zval p1;
#if PHP_MAJOR_VERSION >= 7
  ZVAL_NULL(&p1);
  ZVAL_STRING(&p1, arg);
#else
  INIT_ZVAL(p1);
  ZVAL_STRING(&p1, arg, 1);
#endif
  zval retval;
  zval function_name;
#if PHP_MAJOR_VERSION >= 7
  ZVAL_NULL(&function_name);
  ZVAL_STRING(&function_name, Z_STRVAL_P(cbFnStr));
#else
  INIT_ZVAL(function_name);
  ZVAL_STRING(&function_name, Z_STRVAL_P(cbFnStr), 1);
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
      if (Z_TYPE_P(&retval) == IS_STRING) {
        size_t cstrlen = Z_STRLEN_P(&retval);
        if (cstrlen) {
          // Copy into a private buffer: writing to Z_STRVAL_P in place
          // would corrupt the PHP string (segfault on interned strings).
          char *cstr = estrndup(Z_STRVAL_P(&retval), cstrlen);
          if (cstr) {
            webview_eval(w, cstr);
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
    printf("[DEBUG] Timer callback triggered (interval: %dms)\n", timer_interval_ms);
    printf("[DEBUG] Calling PHP function: %s\n", timerCbFnStr);
    
    zval retval;
    zval function_name;
    
#if PHP_MAJOR_VERSION >= 7
    ZVAL_NULL(&function_name);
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
      
      printf("[DEBUG] Timer callback executed successfully\n");
      
      // If the callback returns a string, execute it as JavaScript
      if (Z_TYPE_P(&retval) == IS_STRING) {
        size_t cstrlen = Z_STRLEN_P(&retval);
        if (cstrlen) {
          // Copy into a private buffer: writing to Z_STRVAL_P in place
          // would corrupt the PHP string (segfault on interned strings).
          char *cstr = estrndup(Z_STRVAL_P(&retval), cstrlen);
          if (cstr) {
            printf("[DEBUG] Timer callback returned JavaScript: %s\n", cstr);
            webview_eval(&wv, cstr);
            efree(cstr);
          }
        }
      }
      zval_dtor(&retval);
    } else {
      printf("[DEBUG] Failed to call timer callback function: %s\n", timerCbFnStr);
    }
    
    zval_dtor(&function_name);
    last_timer_call = current_time;
  }
}

// PHP function to set up a timer callback
PHP_FUNCTION(webview_set_timer)
{
  zval *callbackStr = NULL;
  long interval = 0;
  
  if (zend_parse_parameters(ZEND_NUM_ARGS() TSRMLS_CC, "zl", &callbackStr, &interval) == FAILURE) {
    printf("webview_set_timer: Failed to parse parameters\n");
    RETURN_FALSE;
  }
  
  if (interval <= 0) {
    printf("webview_set_timer: Invalid interval %ld (must be > 0)\n", interval);
    RETURN_FALSE;
  }
  
  // Free previous timer callback string if it exists
  if (timerCbFnStr != NULL) {
    free(timerCbFnStr);
  }
  
  // Copy the callback function name
  timerCbFnStr = strdup(Z_STRVAL_P(callbackStr));
  timer_interval_ms = (int)interval;
  last_timer_call = get_current_time_ms();
  
  printf("[DEBUG] Timer callback set: function=%s, interval=%dms\n", 
         timerCbFnStr, timer_interval_ms);
  
  RETURN_TRUE;
}

