package ru.urovia.app;

public class TrustedOriginTest {
    public static void main(String[] args) {
        String[] accepted = {"https://urovia.ru/", "https://urovia.ru:443/api/auth/me.php", "https://UROVIA.RU/login.html"};
        String[] rejected = {"http://urovia.ru/", "https://urovia.ru:444/", "https://urovia.ru.evil/", "https://urovia.ru@evil/",
            "https://evil@urovia.ru/", "file:///data/data", "content://urovia.ru/", "javascript:alert(1)", "https://urovia.ru./",
            "https://urovia.ru%00.evil/", "intent://urovia.ru/", "https://urovia.ru\\@evil", null};
        for (String url:accepted) if (!TrustedOrigin.contains(url)) throw new AssertionError(url);
        for (String url:rejected) if (TrustedOrigin.contains(url)) throw new AssertionError(url);
        System.out.println("Trusted origin restrictions passed.");
    }
}
