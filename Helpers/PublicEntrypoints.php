<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Apache access rules: only the scripts in public-entrypoints.json may be requested. */
final class PublicEntrypoints
{
    private const REGISTRY_DIRECTIVE = 'SetEnv BOT_PLATFORM_CONFIG_FILE ';

    /**
     * Rules for the engine root; subdirectories inherit them. They match file
     * names, so no other script may have the name of an entry point. They only
     * deny: a "Require all granted" would override an operator's own protection
     * of a subdirectory, such as a password for the log viewer.
     */
    public static function rules(string $root): string
    {
        $scripts = json_decode((string)file_get_contents($root . '/public-entrypoints.json'), true, 3, JSON_THROW_ON_ERROR);
        $names = [];
        foreach ($scripts as $script) {
            if (!is_string($script) || preg_match('~^(?:[a-z-]+/)?[a-z-]+\.php$~D', $script) !== 1 || !is_file($root . '/' . $script)) {
                throw new \RuntimeException('Invalid public entry point');
            }
            $names[] = basename($script, '.php');
        }
        if (!in_array('index.php', $scripts, true)) { throw new \RuntimeException('The webhook entry point is missing'); }
        return '<FilesMatch "^(?!(?:' . implode('|', array_unique($names)) . ')\.php$).*\.php$|^\.">' . "\nRequire all denied\n</FilesMatch>\n";
    }

    public static function install(string $root, string $configFile): void
    {
        $path = $root . '/.htaccess';
        $rules = self::REGISTRY_DIRECTIVE . $configFile . "\n" . self::rules($root);
        if (file_put_contents($path, $rules) === false || !chmod($path, 0644)) {
            throw new \RuntimeException('Access rules could not be written');
        }
    }

    /** Read only the deployment's own pointer if FastCGI did not receive SetEnv. */
    public static function installedRegistry(string $root): ?string
    {
        $path = $root.'/.htaccess';
        if (!is_file($path)) { return null; }
        $handle = @fopen($path, 'rb');
        if (!$handle) { throw new \RuntimeException('Deployment settings unavailable'); }
        $line = fgets($handle);
        fclose($handle);
        if (!$line || !str_starts_with($line, self::REGISTRY_DIRECTIVE)) { return null; }
        $file = rtrim(substr($line, strlen(self::REGISTRY_DIRECTIVE)), "\r\n");
        if (!str_starts_with($file, '/')) { throw new \RuntimeException('Invalid platform registry path'); }
        return $file;
    }

    /** Checks the running web server. Returns the first script with a wrong answer, or null. */
    public static function firstViolation(string $webhookUrl): ?string
    {
        $base = str_ends_with($webhookUrl, '/') ? $webhookUrl : dirname($webhookUrl) . '/';
        foreach (['Bot.php', 'Spotify.php', 'cli_platform.php', 'Helpers/RuntimeConfig.php'] as $script) {
            $ch = curl_init($base . $script);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
            curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (!in_array($status, [403, 404], true)) { return $script; }
        }
        return null;
    }
}
