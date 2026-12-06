<?php

declare(strict_types=1);

namespace App\Core;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class View
{
    public static function create(Config $config, string $basePath): Environment
    {
        $paths = [$basePath . '/app/Shared/View/templates'];

        foreach ($config->section('modules') as $module => $enabled) {
            $dir = $basePath . '/app/Modules/' . $module . '/templates';
            if ($enabled === true && is_dir($dir)) {
                $paths[] = $dir;
            }
        }

        $isProd = $config->string('app.env') === 'production';

        $twig = new Environment(new FilesystemLoader($paths), [
            'cache' => $isProd ? $basePath . '/var/cache/twig' : false,
            'auto_reload' => !$isProd,
            'autoescape' => 'html',
            'strict_variables' => !$isProd,
        ]);

        $app = $config->section('app');
        $twig->addGlobal('app', [
            'name' => $app['name'] ?? 'KodiHub',
            'tagline' => $app['tagline'] ?? '',
            'color' => $app['color'] ?? '#ea580c',
            'url' => $app['url'] ?? '',
            'launch_area' => $app['launch_area'] ?? '',
            'map' => is_array($app['map'] ?? null) ? $app['map'] : [],
            'whatsapp' => is_array($app['contact'] ?? null) ? ($app['contact']['whatsapp'] ?? '') : '',
            'email' => is_array($app['contact'] ?? null) ? ($app['contact']['email'] ?? '') : '',
        ]);

        return $twig;
    }
}
