<?php
declare(strict_types=1);
/**
 * DirAuth — one place for the rules behind Directory passwords
 * (HTTP Basic Auth on a folder). Pure and stateless; the controller and
 * scripts/dir-auth.sh mirror the same shapes.
 *
 * A protected path is docroot-relative: "/" means the whole site, otherwise
 * "/members" (no trailing slash, no . or .. segments, no spaces). The panel
 * hashes the password (SHA-256 crypt, which OLS htpasswd verifies); the
 * privileged script only ever reads that hash from the database.
 */
final class DirAuth {
    public const MAX_PATHS = 20;
    public const MIN_PASS  = 8;
    public const MAX_PASS  = 256;
    public const MAX_LABEL = 60;

    /** docroot-relative path, or null when it is not safe to put in a vhost. */
    public static function path(string $raw): ?string {
        $p = trim($raw);
        if ($p === '') return null;
        if ($p[0] !== '/') $p = '/' . $p;
        if ($p !== '/') $p = rtrim($p, '/');
        if (strlen($p) > 190) return null;
        if (!preg_match('#^/[A-Za-z0-9._~/-]*$#', $p)) return null;
        if (str_contains($p, '//') || preg_match('#/\.\.?(/|$)#', $p)) return null;
        return $p;
    }

    /** Basic-auth login name (no colon: that separates user:hash in htpasswd). */
    public static function user(string $u): bool {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{0,63}$/', $u);
    }

    /** Human name shown in the browser's login dialog. */
    public static function label(string $l): bool {
        return strlen($l) <= self::MAX_LABEL && (bool)preg_match('/^[A-Za-z0-9 ._-]*$/', $l);
    }

    public static function passOk(string $p): bool {
        return strlen($p) >= self::MIN_PASS && strlen($p) <= self::MAX_PASS;
    }

    /** SHA-256 crypt ($5$), the format the pma gate already proves OLS verifies. */
    public static function hash(string $pass): string {
        $salt = substr(strtr(base64_encode(random_bytes(12)), '+', '.'), 0, 16);
        $hash = crypt($pass, '$5$rounds=5000$' . $salt . '$');
        if (!preg_match('/^\$5\$rounds=5000\$[a-zA-Z0-9.\/]{1,16}\$[a-zA-Z0-9.\/]{43}$/', $hash)) {
            throw new RuntimeException('hash generation failed');
        }
        return $hash;
    }

    /** The real folder, only when it exists and stays inside the docroot. */
    public static function target(string $docroot, string $path): ?string {
        $base = realpath($docroot);
        if ($base === false) return null;
        $target = realpath($path === '/' ? $base : $base . $path);
        if ($target === false || !is_dir($target)) return null;
        if ($target !== $base && !str_starts_with($target, $base . DIRECTORY_SEPARATOR)) return null;
        return $target;
    }

    /** OLS realm name for a dir_auth row (alphanumeric, stable). */
    public static function realm(int $id): string {
        return 'dp' . $id;
    }
}
