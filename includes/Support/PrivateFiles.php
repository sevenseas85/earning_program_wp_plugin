<?php
namespace Vorwerk\Portal\Support;

/** Contract attachments: stored under uploads/vw-private/ (web access denied), served only by the REST API. */
final class PrivateFiles
{
    public const MAX_FILES = 5;
    public const MAX_BYTES = 20 * 1024 * 1024;

    private const TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    public static function dir(): string
    {
        return trailingslashit(wp_upload_dir()['basedir']) . 'vw-private';
    }

    public static function ensure_dir(): bool
    {
        $dir = self::dir();
        if (!wp_mkdir_p($dir) || !wp_is_writable($dir)) {
            return false;
        }
        if (!is_file("$dir/.htaccess")) {
            file_put_contents("$dir/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        if (!is_file("$dir/index.php")) {
            file_put_contents("$dir/index.php", "<?php // Silence is golden.\n");
        }
        return is_file("$dir/.htaccess");
    }

    /** True when PHP dropped the whole request body because it exceeded post_max_size. */
    public static function body_too_large(): bool
    {
        $limit = wp_convert_hr_to_bytes((string) ini_get('post_max_size'));
        return $limit > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit;
    }

    /** Normalise one $_FILES entry (single or multiple) to a list. */
    public static function normalise(mixed $files): array
    {
        if (!is_array($files) || !isset($files['name'])) {
            return [];
        }
        if (!is_array($files['name'])) {
            return $files['error'] === UPLOAD_ERR_NO_FILE ? [] : [$files];
        }
        $out = [];
        foreach ($files['name'] as $i => $name) {
            if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = ['name' => $name, 'tmp_name' => $files['tmp_name'][$i], 'size' => $files['size'][$i], 'error' => $files['error'][$i]];
        }
        return $out;
    }

    /** @return string[] human readable problems */
    public static function validate(array $files): array
    {
        $errors = [];
        if (count($files) > self::MAX_FILES) {
            $errors[] = sprintf(__('Attach at most %d files.', 'vorwerk-earning-portal'), self::MAX_FILES);
        }
        foreach ($files as $f) {
            $name = sanitize_file_name((string) $f['name']);
            $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > self::MAX_BYTES) {
                $errors[] = sprintf(__('%s: larger than 20 MB.', 'vorwerk-earning-portal'), $name);
            } elseif ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || !$f['size']) {
                $errors[] = sprintf(__('%s: the upload failed.', 'vorwerk-earning-portal'), $name);
            } elseif (!isset(self::TYPES[$ext]) || self::mime($f['tmp_name']) !== self::TYPES[$ext]) {
                $errors[] = sprintf(__('%s: only real PDF, JPG or PNG files are accepted.', 'vorwerk-earning-portal'), $name);
            }
        }
        return $errors;
    }

    private static function mime(string $path): string
    {
        $info = new \finfo(FILEINFO_MIME_TYPE);
        return (string) $info->file($path);
    }

    /** Move a validated upload into the private folder. Returns row data, or null on failure. */
    public static function store(array $file): ?array
    {
        if (!self::ensure_dir()) {
            return null;
        }
        $mime   = self::mime($file['tmp_name']);
        $stored = bin2hex(random_bytes(24)) . '.vwf';
        $target = self::dir() . '/' . $stored;
        if (!move_uploaded_file($file['tmp_name'], $target)) {
            return null;
        }
        @chmod($target, 0640);
        return [
            'original_name' => substr(sanitize_file_name((string) $file['name']), 0, 255),
            'stored_path'   => $stored,
            'mime_type'     => $mime,
            'file_size'     => (int) filesize($target),
            'sha256'        => (string) hash_file('sha256', $target),
        ];
    }

    public static function remove(string $stored): void
    {
        $path = self::dir() . '/' . basename($stored);
        if (is_file($path)) {
            unlink($path);
        }
    }

    /** Stream a stored file as a download and end the request. */
    public static function send(array $attachment): bool
    {
        $path = self::dir() . '/' . basename($attachment['stored_path']);
        if (!is_file($path)) {
            return false;
        }
        nocache_headers();
        header('Content-Type: ' . $attachment['mime_type']);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $attachment['original_name']) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
