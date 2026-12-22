package ru.urovia.app;

import android.Manifest;
import android.app.Activity;
import android.app.AlertDialog;
import android.content.ActivityNotFoundException;
import android.content.ClipData;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.content.res.Configuration;
import android.graphics.Color;
import android.net.Uri;
import android.net.http.SslError;
import android.os.Build;
import android.os.Bundle;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.webkit.CookieManager;
import android.webkit.PermissionRequest;
import android.webkit.ServiceWorkerClient;
import android.webkit.ServiceWorkerController;
import android.webkit.SslErrorHandler;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;
import java.io.ByteArrayInputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.URL;
import java.net.HttpURLConnection;
import java.util.ArrayList;
import java.util.Collections;
import java.util.List;

/** A dedicated, browser-independent UROVIA client using the device's Android System WebView. */
public final class MainActivity extends Activity {
    private static final int FILE_PICKER = 41;
    private static final int CAMERA_PERMISSION = 42;
    private static final int SAVE_FILE = 43;
    private static final long MAX_DOWNLOAD_BYTES = 100L * 1024L * 1024L;
    private FrameLayout root;
    private WebView web;
    private LinearLayout errorView;
    private TextView errorText;
    private String failedUrl = TrustedOrigin.HOME;
    private ValueCallback<Uri[]> fileCallback;
    private PermissionRequest cameraRequest;
    private String downloadUrl;
    private String downloadCookie;
    private View customView;
    private WebChromeClient.CustomViewCallback customCallback;

    @Override public void onCreate(Bundle saved) {
        super.onCreate(saved);
        root = new FrameLayout(this);
        root.setBackgroundColor(Color.rgb(245, 247, 250));
        setContentView(root);
        root.setOnApplyWindowInsetsListener((view, insets) -> {
            if (Build.VERSION.SDK_INT >= 30) {
                android.graphics.Insets bars = insets.getInsets(WindowInsets.Type.systemBars() | WindowInsets.Type.displayCutout());
                android.graphics.Insets ime = insets.getInsets(WindowInsets.Type.ime());
                view.setPadding(bars.left, bars.top, bars.right, Math.max(bars.bottom, ime.bottom));
            } else {
                // Older Android does not force edge-to-edge; use normal decor fitting.
                view.setPadding(0, 0, 0, 0);
            }
            return insets;
        });
        if (Build.VERSION.SDK_INT >= 30) {
            getWindow().setDecorFitsSystemWindows(false);
            root.requestApplyInsets();
        }
        try {
            web = new WebView(this);
            configure();
            root.addView(web, new FrameLayout.LayoutParams(-1, -1));
            // Do not restore a saved URL/intent supplied by another application.
            web.loadUrl(TrustedOrigin.HOME);
        } catch (RuntimeException unavailable) {
            error("Не удалось запустить Android System WebView. Проверьте обновление компонента в настройках устройства.");
        }
    }

    @SuppressWarnings({"SetJavaScriptEnabled", "deprecation"})
    private void configure() {
        WebSettings settings = web.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(false);
        settings.setAllowFileAccessFromFileURLs(false);
        settings.setAllowUniversalAccessFromFileURLs(false);
        settings.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        settings.setGeolocationEnabled(false);
        settings.setMediaPlaybackRequiresUserGesture(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(false);
        settings.setSupportMultipleWindows(false);
        settings.setSaveFormData(false);
        settings.setCacheMode(WebSettings.LOAD_DEFAULT);
        if (Build.VERSION.SDK_INT >= 24) {
            ServiceWorkerController workers = ServiceWorkerController.getInstance();
            workers.getServiceWorkerWebSettings().setAllowFileAccess(false);
            workers.getServiceWorkerWebSettings().setAllowContentAccess(false);
            workers.setServiceWorkerClient(new ServiceWorkerClient() {
                @Override public WebResourceResponse shouldInterceptRequest(WebResourceRequest request) {
                    return TrustedOrigin.contains(request.getUrl().toString()) ? null : blocked();
                }
            });
        }
        if (Build.VERSION.SDK_INT >= 26) settings.setSafeBrowsingEnabled(true);
        settings.setUserAgentString(settings.getUserAgentString() + " UROVIAAndroid/1.0.0");
        WebView.setWebContentsDebuggingEnabled(false);
        CookieManager cookies = CookieManager.getInstance();
        cookies.setAcceptCookie(true);
        cookies.setAcceptThirdPartyCookies(web, false);

        web.setWebViewClient(new WebViewClient() {
            @Override public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                String url = request.getUrl().toString();
                if (TrustedOrigin.contains(url)) return false;
                if (request.isForMainFrame() && TrustedOrigin.contains(view.getUrl())) offerExternal(url);
                return true;
            }
            @Override public boolean shouldOverrideUrlLoading(WebView view, String url) {
                if (TrustedOrigin.contains(url)) return false;
                if (TrustedOrigin.contains(view.getUrl())) offerExternal(url);
                return true;
            }
            @Override public WebResourceResponse shouldInterceptRequest(WebView view, WebResourceRequest request) {
                String url = request.getUrl().toString();
                if (TrustedOrigin.contains(url)) return null;
                // data: and blob: are in-document resources, not network origins.
                if (!request.isForMainFrame() && ("data".equals(request.getUrl().getScheme())
                        || ("blob".equals(request.getUrl().getScheme()) && TrustedOrigin.contains(url.substring(5))))) {
                    return null;
                }
                return blocked();
            }
            @Override public void onPageStarted(WebView view, String url, android.graphics.Bitmap favicon) {
                if (!TrustedOrigin.contains(url)) {
                    view.stopLoading();
                    error("Открытие сторонней страницы заблокировано.");
                    return;
                }
                cancelCamera();
                hideError();
            }
            @Override public void onPageFinished(WebView view, String url) {
                if (TrustedOrigin.contains(url)) installNativeLifecycleSignal();
            }
            @Override public void onReceivedSslError(WebView view, SslErrorHandler handler, SslError error) {
                handler.cancel();
                if (error != null && java.util.Objects.equals(error.getUrl(), view.getUrl())) {
                    failedUrl = TrustedOrigin.contains(view.getUrl()) ? view.getUrl() : TrustedOrigin.HOME;
                    error("Не удалось подтвердить безопасность соединения UROVIA. Проверьте сеть и дату устройства.");
                }
            }
            @Override public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) {
                    failedUrl = TrustedOrigin.contains(request.getUrl().toString()) ? request.getUrl().toString() : TrustedOrigin.HOME;
                    error("Не удалось открыть UROVIA. Проверьте подключение к интернету и повторите.");
                }
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback,
                                                        FileChooserParams params) {
                cancelFile();
                if (!TrustedOrigin.contains(view.getUrl())) return false;
                fileCallback = callback;
                try {
                    Intent picker = params.createIntent();
                    // Use the system's user-selected file picker, never broad filesystem permission.
                    picker.setAction(Intent.ACTION_GET_CONTENT);
                    picker.addCategory(Intent.CATEGORY_OPENABLE);
                    picker.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                    startActivityForResult(picker, FILE_PICKER);
                } catch (ActivityNotFoundException | SecurityException ex) {
                    cancelFile();
                    toast("На устройстве нет доступного приложения выбора файлов.");
                }
                return true;
            }
            @Override public void onPermissionRequest(PermissionRequest request) {
                runOnUiThread(() -> askCamera(request));
            }
            @Override public void onPermissionRequestCanceled(PermissionRequest request) {
                runOnUiThread(() -> { if (cameraRequest == request) cameraRequest = null; });
            }
            @Override public void onShowCustomView(View view, CustomViewCallback callback) {
                if (!TrustedOrigin.contains(web.getUrl()) || customView != null) {
                    callback.onCustomViewHidden(); return;
                }
                customView = view;
                customCallback = callback;
                web.setVisibility(View.GONE);
                root.addView(view, new FrameLayout.LayoutParams(-1, -1));
            }
            @Override public void onHideCustomView() { closeCustomView(); }
        });
        web.setDownloadListener((url, agent, disposition, mime, length) -> saveDownload(url, disposition, mime, length));
    }

    private static WebResourceResponse blocked() {
        return new WebResourceResponse("text/plain", "utf-8", 403, "Blocked",
            Collections.emptyMap(), new ByteArrayInputStream(new byte[0]));
    }

    private void offerExternal(String url) {
        if (!TrustedOrigin.externalHttps(url)) {
            toast("Эта ссылка не поддерживается."); return;
        }
        if (isFinishing()) return;
        // Never place third-party pages inside the authenticated UROVIA WebView.
        new AlertDialog.Builder(this).setTitle("Открыть в браузере?")
            .setMessage(Uri.parse(url).getHost())
            .setNegativeButton("Отмена", null)
            .setPositiveButton("Открыть", (d,w) -> {
                try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)).addCategory(Intent.CATEGORY_BROWSABLE)); }
                catch (ActivityNotFoundException | SecurityException ex) { toast("Браузер недоступен."); }
            }).show();
    }

    private void askCamera(PermissionRequest request) {
        if (!TrustedOrigin.contains(request.getOrigin().toString()) || !TrustedOrigin.contains(web.getUrl())
                || request.getResources().length != 1
                || !PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(request.getResources()[0])) {
            request.deny(); return;
        }
        if (cameraRequest != null) { request.deny(); return; }
        cameraRequest = request;
        if (checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) {
            new AlertDialog.Builder(this).setTitle("Разрешить камеру UROVIA?")
                .setMessage("Для сканирования QR-кодов и бумажных работ.")
                .setNegativeButton("Отмена", (d,w) -> cancelCamera())
                .setPositiveButton("Разрешить", (d,w) -> completeCamera(true))
                .setOnCancelListener(d -> cancelCamera()).show();
        } else {
            requestPermissions(new String[]{Manifest.permission.CAMERA}, CAMERA_PERMISSION);
        }
    }

    private void completeCamera(boolean allowed) {
        PermissionRequest pending = cameraRequest;
        cameraRequest = null;
        if (pending == null) return;
        if (allowed && TrustedOrigin.contains(web.getUrl()) && TrustedOrigin.contains(pending.getOrigin().toString()))
            pending.grant(new String[]{PermissionRequest.RESOURCE_VIDEO_CAPTURE});
        else pending.deny();
    }

    private void cancelCamera() { completeCamera(false); }

    @Override public void onRequestPermissionsResult(int code, String[] permissions, int[] results) {
        super.onRequestPermissionsResult(code, permissions, results);
        if (code == CAMERA_PERMISSION) completeCamera(results.length == 1 && results[0] == PackageManager.PERMISSION_GRANTED);
    }

    private void cancelFile() {
        if (fileCallback != null) { fileCallback.onReceiveValue(null); fileCallback = null; }
    }

    private boolean checkedContentUri(Uri uri) {
        return uri != null && "content".equals(uri.getScheme()) && uri.getAuthority() != null
            && !getPackageName().equals(uri.getAuthority()) && !uri.getAuthority().startsWith(getPackageName()+".")
            && checkUriPermission(uri, android.os.Process.myPid(),android.os.Process.myUid(),Intent.FLAG_GRANT_READ_URI_PERMISSION)==PackageManager.PERMISSION_GRANTED;
    }

    @Override protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode == FILE_PICKER && fileCallback != null) {
            ValueCallback<Uri[]> callback = fileCallback; fileCallback = null;
            List<Uri> valid = new ArrayList<>();
            if (resultCode == RESULT_OK && data != null && TrustedOrigin.contains(web.getUrl())) {
                ClipData clip = data.getClipData();
                if (clip != null) {
                    for (int i=0; i<clip.getItemCount(); i++) {
                        Uri uri = clip.getItemAt(i).getUri();
                        if (!checkedContentUri(uri)) { valid.clear(); break; }
                        valid.add(uri);
                    }
                } else if (checkedContentUri(data.getData())) valid.add(data.getData());
            }
            callback.onReceiveValue(valid.isEmpty() ? null : valid.toArray(new Uri[0]));
        } else if (requestCode == SAVE_FILE) {
            String url = downloadUrl, cookie = downloadCookie;
            downloadUrl = downloadCookie = null;
            Uri target = data == null ? null : data.getData();
            if (resultCode == RESULT_OK && target != null && "content".equals(target.getScheme()) && TrustedOrigin.contains(url)) {
                new Thread(() -> writeDownload(url, cookie, target)).start();
            }
        }
    }

    private void saveDownload(String url, String disposition, String mime, long length) {
        if (!TrustedOrigin.contains(url) || !TrustedOrigin.contains(web.getUrl())) {
            toast("Этот файл сохраните через браузер. Некоторые экспорты CSV доступны только в веб-версии.");
            return;
        }
        if (length > MAX_DOWNLOAD_BYTES || downloadUrl != null) {
            toast("Скачивание недоступно: файл больше 100 МБ или другое скачивание уже начато."); return;
        }
        downloadUrl = url;
        downloadCookie = CookieManager.getInstance().getCookie(url);
        Intent save = new Intent(Intent.ACTION_CREATE_DOCUMENT).addCategory(Intent.CATEGORY_OPENABLE);
        // Keep HTML/script responses from being labelled as executable content.
        save.setType(mime != null && !mime.isEmpty() ? mime : "application/octet-stream");
        save.putExtra(Intent.EXTRA_TITLE, URLUtil.guessFileName(url, disposition, mime));
        try { startActivityForResult(save, SAVE_FILE); }
        catch (ActivityNotFoundException | SecurityException ex) {
            downloadUrl = downloadCookie = null; toast("Не удалось открыть выбор папки.");
        }
    }

    private void writeDownload(String url, String cookie, Uri target) {
        HttpURLConnection conn = null;
        boolean complete = false;
        try {
            conn = (HttpURLConnection) new URL(url).openConnection();
            conn.setInstanceFollowRedirects(false);
            conn.setConnectTimeout(15000); conn.setReadTimeout(30000);
            if (cookie != null) conn.setRequestProperty("Cookie", cookie);
            int status = conn.getResponseCode();
            if (status != 200 || (long)conn.getContentLength() > MAX_DOWNLOAD_BYTES) throw new java.io.IOException();
            try (InputStream input = conn.getInputStream(); OutputStream output = getContentResolver().openOutputStream(target,"w")) {
                if (output == null) throw new java.io.IOException();
                byte[] buffer = new byte[16384];
                long total=0; int size;
                while ((size=input.read(buffer)) != -1) {
                    total+=size;
                    if (total>MAX_DOWNLOAD_BYTES) throw new java.io.IOException();
                    output.write(buffer,0,size);
                }
            }
            complete=true;
        } catch (java.io.IOException | RuntimeException ex) {
            // The chosen document may be partial; never silently claim a completed download.
        } finally {
            if (conn!=null) conn.disconnect();
            final boolean ok=complete;
            runOnUiThread(() -> toast(ok ? "Файл сохранён." : "Не удалось полностью сохранить файл. Повторите скачивание."));
        }
    }

    private void closeCustomView() {
        if (customView == null) return;
        root.removeView(customView);
        customView = null;
        web.setVisibility(View.VISIBLE);
        WebChromeClient.CustomViewCallback callback = customCallback; customCallback=null;
        if (callback != null) callback.onCustomViewHidden();
    }

    private void installNativeLifecycleSignal() {
        if (web==null || !TrustedOrigin.contains(web.getUrl())) return;
        // One-way signal to existing assessment code; no native JavaScript interface.
        web.evaluateJavascript("(function(){if(location.origin!=='https://urovia.ru')return;"
            +"if(!window.__uroviaAndroidLifecycle){window.__uroviaAndroidLifecycle=true;"
            +"window.addEventListener('urovia:assessment-state',function(e){if(e.detail&&e.detail.active&&window.__uroviaSplit)"
            +"setTimeout(function(){window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true}));},0);});}"
            +"window.__uroviaSplit="+isSplit()+";})()",null);
    }

    private boolean isSplit() {
        return Build.VERSION.SDK_INT>=24 && isInMultiWindowMode();
    }

    private void nativeExit(boolean persisted) {
        if (web==null || !TrustedOrigin.contains(web.getUrl())) return;
        web.evaluateJavascript("if(location.origin==='https://urovia.ru')window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:"+persisted+"}));",null);
    }

    @SuppressWarnings("deprecation")
    @Override public void onMultiWindowModeChanged(boolean multi) {
        super.onMultiWindowModeChanged(multi);
        installNativeLifecycleSignal();
        if (multi) nativeExit(true);
    }

    @android.annotation.TargetApi(26)
    @Override public void onMultiWindowModeChanged(boolean multi, Configuration config) {
        super.onMultiWindowModeChanged(multi,config);
        installNativeLifecycleSignal();
        if (multi) nativeExit(true);
    }

    @Override protected void onPause() {
        nativeExit(true); // strict attempt only; ordinary mode's cached page is not an explicit exit.
        if (web!=null) web.onPause();
        if (web!=null) CookieManager.getInstance().flush();
        super.onPause();
    }

    @Override protected void onResume() {
        super.onResume();
        if (web!=null) { web.onResume(); installNativeLifecycleSignal(); if (isSplit()) nativeExit(true); }
    }

    @Override public void onBackPressed() {
        if (customView!=null) { closeCustomView(); return; }
        if (errorView!=null && errorView.getVisibility()==View.VISIBLE) hideError();
        if (web!=null && web.canGoBack()) { web.goBack(); return; }
        new AlertDialog.Builder(this).setTitle("Выйти из UROVIA?")
            .setMessage("Если открыто задание, выход может завершить текущую попытку.")
            .setNegativeButton("Отмена",null)
            .setPositiveButton("Выйти",(d,w)->{nativeExit(false); finish();}).show();
    }

    @Override protected void onDestroy() {
        cancelFile(); cancelCamera(); closeCustomView();
        if (web!=null) { if(web.getParent() instanceof ViewGroup) ((ViewGroup)web.getParent()).removeView(web); web.destroy(); web=null; }
        super.onDestroy();
    }

    private void toast(String message) { Toast.makeText(this,message,Toast.LENGTH_LONG).show(); }
    private void error(String message) {
        if (errorView==null) {
            errorView=new LinearLayout(this);
            errorView.setOrientation(LinearLayout.VERTICAL);
            errorView.setGravity(android.view.Gravity.CENTER);
            errorView.setPadding(36,36,36,36);
            errorView.setBackgroundColor(Color.WHITE);
            errorText=new TextView(this); errorText.setTextSize(18); errorText.setGravity(android.view.Gravity.CENTER);
            errorView.addView(errorText,new LinearLayout.LayoutParams(-1,-2));
            Button retry=new Button(this); retry.setText("Повторить"); retry.setOnClickListener(v -> {
                if (web==null) { recreate(); return; }
                hideError(); web.loadUrl(failedUrl);
            });
            errorView.addView(retry,new LinearLayout.LayoutParams(-2,-2));
            root.addView(errorView,new FrameLayout.LayoutParams(-1,-1));
        }
        errorText.setText(message); errorView.setVisibility(View.VISIBLE);
    }
    private void hideError() { if (errorView!=null) errorView.setVisibility(View.GONE); }
}
