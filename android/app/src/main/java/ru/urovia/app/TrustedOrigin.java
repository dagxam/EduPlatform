package ru.urovia.app;

import java.net.URI;

/** Exact HTTPS origin (not substring matching or a general URL allowlist). */
final class TrustedOrigin {
    static final String HOME = "https://urovia.ru/";

    static boolean contains(String raw) {
        try {
            URI uri = URI.create(raw);
            return "https".equalsIgnoreCase(uri.getScheme())
                && "urovia.ru".equalsIgnoreCase(uri.getHost())
                && uri.getRawUserInfo() == null
                && (uri.getPort() == -1 || uri.getPort() == 443);
        } catch (IllegalArgumentException | NullPointerException ex) {
            return false;
        }
    }

    static boolean externalHttps(String raw) {
        try {
            URI uri = URI.create(raw);
            return "https".equalsIgnoreCase(uri.getScheme())
                && uri.getHost() != null && uri.getRawUserInfo() == null
                && (uri.getPort() == -1 || uri.getPort() == 443);
        } catch (IllegalArgumentException | NullPointerException ex) {
            return false;
        }
    }

    private TrustedOrigin() {}
}
