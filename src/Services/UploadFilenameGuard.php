<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeps WordPress from giving a new upload the name of a file this
 * plugin still holds in a bucket.
 *
 * WordPress picks an upload's name by looking only at the local folder.
 * Once retention has removed an offloaded file's local copy, the same
 * name looks free, so a second upload of `report.pdf` is saved as
 * `report.pdf` again instead of `report-1.pdf`. Its push then meets the
 * first file's object at the same key and fails as a collision, and a
 * later local cleanup could delete the only copy of the new file. This
 * happened on a live site in November 2026. See
 * plan/07-OPEN-QUESTIONS.md #57.
 *
 * The filter runs after WordPress has made the name unique on disk. If
 * the name, any of the alternate extensions WordPress checked, or a
 * sub-size of them (`-300x200`, `-scaled`, `-rotated`) is held, it
 * moves on to `-1`, `-2` and so on, just as WordPress does for a local
 * file. Derived names follow the base name, and the PDF preview and
 * crops also pass through `wp_unique_filename`, so they are covered too.
 */
final class UploadFilenameGuard
{
    private const MAX_ATTEMPTS = 1000;

    public function __construct(
        private readonly MediaObjectFileRepository $files = new MediaObjectFileRepository()
    ) {
    }

    public function register(): void
    {
        add_filter('wp_unique_filename', [$this, 'filter'], 10, 6);
    }

    /**
     * @param array<string, string> $altFilenames keyed by extension with its dot
     */
    public function filter(string $filename, string $ext, string $dir, mixed $uniqueFilenameCallback = null, array $altFilenames = [], int|string $number = ''): string
    {
        // A caller that supplies its own naming callback decides the
        // name itself; WordPress's uploads never do.
        if ($uniqueFilenameCallback !== null && is_callable($uniqueFilenameCallback)) {
            return $filename;
        }

        $relativeDir = self::relativeDir($dir, (string) (wp_get_upload_dir()['basedir'] ?? ''));

        if ($relativeDir === null || $filename === '') {
            return $filename;
        }

        $parts = self::split($filename, $number);

        $held = $this->files->heldFilenamesInFolder(get_current_blog_id(), $relativeDir, $parts['stem']);

        if ($held === []) {
            return $filename;
        }

        $folder = trailingslashit($dir);
        $listing = null;

        $takenOnDisk = static function (string $name) use ($folder, $dir, &$listing): bool {
            if (file_exists($folder . $name)) {
                return true;
            }

            if (! function_exists('_wp_check_existing_file_names')) {
                return false;
            }

            if ($listing === null) {
                $listing = array_values(array_diff(@scandir($dir) ?: [], ['.', '..']));
            }

            return $listing !== [] && _wp_check_existing_file_names($name, $listing);
        };

        return self::firstFreeName($filename, array_keys($altFilenames), $number, $held, $takenOnDisk);
    }

    /**
     * The first of `$filename`, `stem-(n+1).ext`, `stem-(n+2).ext`, ...
     * that is neither held nor taken on disk, in any of the alternate
     * extensions. Gives up and returns the last candidate after
     * MAX_ATTEMPTS, so a broken listing can never hang an upload.
     *
     * @param array<int, string> $altExtensions with their dots, e.g. ".webp"
     * @param array<int, string> $held lowercased names in the same folder
     * @param callable(string): bool $takenOnDisk
     */
    public static function firstFreeName(string $filename, array $altExtensions, int|string $number, array $held, callable $takenOnDisk): string
    {
        $parts = self::split($filename, $number);
        $extensions = array_values(array_unique(array_merge([$parts['ext']], $altExtensions)));
        $heldIndex = array_fill_keys($held, true);
        $candidateStem = $parts['fname'];
        $next = $parts['number'];

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            if (! self::isTaken($candidateStem, $extensions, $heldIndex, $held, $attempt > 0 ? $takenOnDisk : null)) {
                break;
            }

            $next++;
            $candidateStem = $parts['stem'] . '-' . $next;
        }

        return $candidateStem . $parts['ext'];
    }

    /**
     * The uploads-relative folder for `$dir`, '' for the uploads root,
     * or null when `$dir` is outside the site's uploads folder.
     */
    public static function relativeDir(string $dir, string $basedir): ?string
    {
        if ($basedir === '') {
            return null;
        }

        $dir = rtrim(wp_normalize_path($dir), '/');
        $basedir = rtrim(wp_normalize_path($basedir), '/');

        if ($dir === $basedir) {
            return '';
        }

        return str_starts_with($dir, $basedir . '/') ? substr($dir, strlen($basedir) + 1) : null;
    }

    /**
     * Splits WordPress's chosen name into the stem it numbers, the name
     * without its extension, the extension and the number in use.
     * `$number` is what WordPress passed: '' when it added no number,
     * otherwise the name ends in `-$number`.
     *
     * @return array{stem: string, fname: string, ext: string, number: int}
     */
    private static function split(string $filename, int|string $number): array
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $ext = $extension === '' ? '' : '.' . $extension;
        $fname = $ext === '' ? $filename : substr($filename, 0, -strlen($ext));
        $suffix = '-' . $number;

        if ($number !== '' && str_ends_with($fname, $suffix)) {
            return ['stem' => substr($fname, 0, -strlen($suffix)), 'fname' => $fname, 'ext' => $ext, 'number' => (int) $number];
        }

        return ['stem' => $fname, 'fname' => $fname, 'ext' => $ext, 'number' => 0];
    }

    /**
     * WordPress already checked the first candidate on disk, so
     * `$takenOnDisk` is only passed for the numbered ones that follow.
     *
     * @param array<int, string> $extensions
     * @param array<string, true> $heldIndex
     * @param array<int, string> $held
     */
    private static function isTaken(string $fname, array $extensions, array $heldIndex, array $held, ?callable $takenOnDisk): bool
    {
        foreach ($extensions as $ext) {
            $name = $fname . $ext;

            if (isset($heldIndex[strtolower($name)])) {
                return true;
            }

            $subSize = '/^' . preg_quote($fname, '/') . '-(?:\d+x\d+|scaled|rotated)' . preg_quote($ext, '/') . '$/i';

            foreach ($held as $heldName) {
                if (preg_match($subSize, $heldName)) {
                    return true;
                }
            }

            if ($takenOnDisk !== null && $takenOnDisk($name)) {
                return true;
            }
        }

        return false;
    }
}
