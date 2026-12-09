<?php

declare(strict_types=1);

/**
 * Derafu: Symfony Form Bundle - Integrates derafu/form with Symfony.
 *
 * Copyright (c) 2026 Esteban De La Fuente Rubio / Derafu <https://www.derafu.dev>
 * Licensed under the MIT License.
 * See LICENSE file for more details.
 */

namespace Derafu\FormBundle\DependencyInjection\Compiler;

use Composer\InstalledVersions;
use Derafu\Array\ArrayReader;
use Derafu\Value\ValueType;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * Ensures that derafu/form JS assets are registered in the project's
 * importmap.php so bare module specifiers resolve in the browser.
 *
 * Runs at container compilation time (cache:clear / first boot).
 * Idempotent: only adds entries that are not already present.
 */
final class ImportMapEntriesPass implements CompilerPassInterface
{
    /** Namespace prefix registered by DerafuFormBundle::prependExtension(). */
    private const string NAMESPACE = 'derafu-form';

    /**
     * The directory of the JS files of derafu/form, where Composer installed
     * the package (also with a custom vendor directory).
     */
    public static function scriptsDirectory(): string
    {
        return InstalledVersions::getInstallPath('derafu/form') . '/resources/js';
    }

    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        $projectDir = ArrayReader::fromArray($container->getParameterBag()->all())
            ->requireString('kernel.project_dir');
        $importMapPath = $projectDir . '/importmap.php';

        if (!is_file($importMapPath)) {
            return;
        }

        $original = @file_get_contents($importMapPath);
        if ($original === false) {
            throw new RuntimeException(sprintf('Cannot read import map: %s', $importMapPath));
        }

        $entries = $this->discoverEntries();
        $current = ArrayReader::fromArray(
            ['entries' => require $importMapPath],
            source: $importMapPath,
        )->requireMapOf('entries', ValueType::map());
        $missing = array_diff_key($entries, $current);

        if (empty($missing)) {
            return;
        }

        $content = $this->render($original, array_merge($current, $missing));
        if (@file_put_contents($importMapPath, $content) !== strlen($content)) {
            throw new RuntimeException(sprintf('Cannot write import map: %s', $importMapPath));
        }
    }

    /** @return array<string, array<string, string>> */
    private function discoverEntries(): array
    {
        $entries = [];

        foreach (glob(self::scriptsDirectory() . '/*.js') ?: [] as $file) {
            $logicalPath           = self::NAMESPACE . '/' . basename($file);
            $entries[$logicalPath] = ['path' => $logicalPath];
        }

        return $entries;
    }

    /** @param array<string, array<string, mixed>> $entries */
    private function render(string $original, array $entries): string
    {
        $returnPos = strrpos($original, 'return [');
        $header    = $returnPos !== false
            ? substr($original, 0, $returnPos)
            : "<?php\n\ndeclare(strict_types=1);\n\n";

        $lines = [$header . "return [\n"];

        foreach ($entries as $specifier => $config) {
            $lines[] = '    ' . var_export($specifier, true) . " => [\n";
            foreach ($config as $key => $value) {
                $lines[] = '        ' . var_export($key, true) . ' => ' . var_export($value, true) . ",\n";
            }
            $lines[] = "    ],\n";
        }

        $lines[] = "];\n";

        return implode('', $lines);
    }
}
