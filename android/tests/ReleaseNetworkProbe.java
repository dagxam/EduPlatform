package ru.urovia.ci;

import java.net.InetAddress;
import java.net.URL;
import javax.net.ssl.HttpsURLConnection;

/** CI only, not packaged in the app: compare the runner and guest on the same public HTTPS origin. */
public final class ReleaseNetworkProbe {
    public static void main(String[] args) throws Exception {
        final URL url = new URL("https://urovia.ru/login.html");
        for (int attempt = 1; attempt <= 4; attempt++) {
            HttpsURLConnection connection = null;
            try {
                System.out.println("UROVIA DNS addresses: " + InetAddress.getAllByName(url.getHost()).length);
                connection = (HttpsURLConnection) url.openConnection();
                connection.setRequestMethod("HEAD");
                connection.setConnectTimeout(5000);
                connection.setReadTimeout(5000);
                connection.setInstanceFollowRedirects(false);
                int status = connection.getResponseCode();
                System.out.println("UROVIA HTTPS: " + status);
                if (status >= 200 && status < 400) return;
            } catch (Exception e) {
                System.out.println("UROVIA public connectivity: " + e.getClass().getSimpleName() + ": " + e.getMessage());
            } finally { if (connection != null) connection.disconnect(); }
            if (attempt < 4) Thread.sleep(2000L);
        }
        throw new IllegalStateException("Android could not reach UROVIA using its ordinary DNS and trusted HTTPS connection.");
    }
}
