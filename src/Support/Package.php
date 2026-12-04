<?php

namespace MKCore\Support;

/**
 * Name, version and author of a theme or plugin, read from its file header.
 */
final class Package
{
    public function __construct(
        public readonly string $type,        // label shown above the name, e.g. "Motyw", "Plugin"
        public readonly string $name,
        public readonly string $version = '',
        public readonly string $author = '',
        public readonly string $authorUri = '',
        public readonly string $description = '',
        public readonly string $image = '',  // optional thumbnail URL
        public readonly string $icon = 'dashicons-admin-plugins',
    ) {
    }

    public static function fromTheme(\WP_Theme $theme, string $type = 'Motyw'): self
    {
        return new self(
            type: $type,
            name: (string) $theme->get('Name'),
            version: (string) $theme->get('Version'),
            author: wp_strip_all_tags((string) $theme->get('Author')),
            authorUri: (string) $theme->get('AuthorURI'),
            description: wp_strip_all_tags((string) $theme->get('Description')),
            image: (string) $theme->get_screenshot(),
            icon: 'dashicons-admin-appearance',
        );
    }

    public static function fromPluginFile(string $file, string $type = 'Plugin', string $icon = 'dashicons-admin-plugins'): ?self
    {
        if (!is_readable($file)) {
            return null;
        }

        $data = get_file_data($file, [
            'name' => 'Plugin Name',
            'version' => 'Version',
            'author' => 'Author',
            'authorUri' => 'Author URI',
            'description' => 'Description',
        ]);

        if ($data['name'] === '') {
            return null;
        }

        return new self(
            type: $type,
            name: $data['name'],
            version: $data['version'],
            author: $data['author'],
            authorUri: $data['authorUri'],
            description: $data['description'],
            icon: $icon,
        );
    }
}
