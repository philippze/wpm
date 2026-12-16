<?php

$requests = isset($args) && is_array($args) ? $args : [];
$results = [];

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-theme-upgrader.php';

$hasPlugins = false;
$hasThemes = false;
foreach ($requests as $request) {
    $hasPlugins = $hasPlugins || strpos((string) $request, 'plugin:') === 0;
    $hasThemes = $hasThemes || strpos((string) $request, 'theme:') === 0;
}

if ($hasPlugins) {
    delete_site_transient('update_plugins');
    wp_update_plugins();
}
if ($hasThemes) {
    delete_site_transient('update_themes');
    wp_update_themes();
}

$pluginUpdates = get_site_transient('update_plugins');
$themeUpdates = get_site_transient('update_themes');
$plugins = $hasPlugins ? get_plugins() : [];
$themes = $hasThemes ? wp_get_themes() : [];

foreach ($requests as $request) {
    if (!is_string($request) || preg_match('/^(plugin|theme):([A-Za-z0-9][A-Za-z0-9._-]*)$/D', $request, $matches) !== 1) {
        continue;
    }

    [, $type, $slug] = $matches;
    $key = $type . ':' . $slug;
    try {
        if ($type === 'plugin') {
            $pluginFile = null;
            $currentVersion = null;
            foreach ($plugins as $file => $pluginData) {
                if (strpos($file, $slug . '/') === 0) {
                    $pluginFile = $file;
                    $currentVersion = $pluginData['Version'] ?? null;
                    break;
                }
            }
            if ($pluginFile === null) {
                throw new RuntimeException('Plugin is not installed on production.');
            }

            $update = is_object($pluginUpdates) ? ($pluginUpdates->response[$pluginFile] ?? null) : null;
            if ($update === null) {
                $results[$key] = ['status' => 'current', 'version' => $currentVersion];
                continue;
            }

            $upgrader = new Plugin_Upgrader(new WP_Upgrader_Skin());
            $archive = $upgrader->download_package($update->package ?? false, false, ['plugin' => $pluginFile]);
            if (is_wp_error($archive)) {
                throw new RuntimeException($archive->get_error_message());
            }
            if (!is_string($archive) || !is_file($archive)) {
                throw new RuntimeException('WordPress did not return a downloaded plugin archive.');
            }
            $results[$key] = ['status' => 'update', 'version' => $update->new_version ?? null, 'path' => $archive];
            continue;
        }

        $theme = $themes[$slug] ?? null;
        if ($theme === null || !$theme->exists()) {
            throw new RuntimeException('Theme is not installed on production.');
        }
        $currentVersion = $theme->get('Version');
        $update = is_object($themeUpdates) ? ($themeUpdates->response[$slug] ?? null) : null;
        if ($update === null) {
            $results[$key] = ['status' => 'current', 'version' => $currentVersion];
            continue;
        }

        $upgrader = new Theme_Upgrader(new WP_Upgrader_Skin());
        $archive = $upgrader->download_package($update->package ?? false, false, ['theme' => $slug]);
        if (is_wp_error($archive)) {
            throw new RuntimeException($archive->get_error_message());
        }
        if (!is_string($archive) || !is_file($archive)) {
            throw new RuntimeException('WordPress did not return a downloaded theme archive.');
        }
        $results[$key] = ['status' => 'update', 'version' => $update->new_version ?? null, 'path' => $archive];
    } catch (Throwable $exception) {
        $results[$key] = ['status' => 'error', 'message' => $exception->getMessage()];
    }
}

echo "WPM_PRODUCTION_UPDATE_RESULT_START\n";
$json = json_encode($results, JSON_UNESCAPED_SLASHES);
echo $json === false ? '{}' : $json;
echo "\nWPM_PRODUCTION_UPDATE_RESULT_END\n";