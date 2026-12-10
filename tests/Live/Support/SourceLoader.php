<?php
namespace verbb\shippy\tests\Live\Support;

use PharData;
use RuntimeException;

/**
 * Loads Shippy's classes from another copy of `src`, such as a released tag, so its results can be compared with
 * the working copy. Test support classes still load from this checkout.
 */
class SourceLoader
{
    public static function fromRef(string $repositoryRoot, string $ref): string
    {
        $directory = sys_get_temp_dir() . '/shippy-live-' . preg_replace('/[^\w.-]/', '_', $ref) . '-' . getmypid();
        $tar = "{$directory}.tar";

        // Arguments are passed as a list, so the ref is never interpreted by a shell
        $process = proc_open(['git', '-C', $repositoryRoot, 'archive', '--format=tar', '-o', $tar, $ref, 'src'], [2 => ['pipe', 'w']], $pipes);
        $error = stream_get_contents($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException("Couldn’t read `{$ref}`: " . trim($error));
        }

        (new PharData($tar))->extractTo($directory, null, true);
        unlink($tar);

        // The copy is only needed while this run is loading classes from it
        register_shutdown_function(function() use ($directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($directory);
        });

        return "{$directory}/src";
    }

    public static function register(string $source): void
    {
        $source = rtrim(realpath($source) ?: throw new RuntimeException("No Shippy source at {$source}."), '/');

        spl_autoload_register(function(string $class) use ($source) {
            if (!str_starts_with($class, 'verbb\\shippy\\') || str_starts_with($class, 'verbb\\shippy\\tests\\')) {
                return;
            }

            $file = $source . '/' . str_replace('\\', '/', substr($class, strlen('verbb\\shippy\\'))) . '.php';

            if (is_file($file)) {
                require $file;
            }
        }, true, true);
    }
}
