<?php

declare(strict_types=1);

namespace App\Tests\Module;

use PHPUnit\Framework\TestCase;

final class ModuleStateUsageGuardTest extends TestCase
{
    public function testOnlyFoundationAndPluginControlsMayUseModuleState(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (str_starts_with($path, 'src/Module/') || in_array($path, ['src/Admin/UI/Crud/PluginCrudController.php', 'src/Command/PluginEnableCommand.php', 'src/Command/PluginDisableCommand.php'], true)) {
                continue;
            }
            if (preg_match('/\bModuleState\b/', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = $path;
            }
        }
        self::assertSame([], $offenders);
    }
}
