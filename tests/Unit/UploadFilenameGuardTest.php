<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Services\UploadFilenameGuard;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * A new upload must never be given the name of a file this plugin still
 * holds in a bucket, even when the local copy is gone. The live case
 * (plan/07-OPEN-QUESTIONS.md #57): a re-uploaded PDF took the old
 * offloaded PDF's name and its push failed as a collision.
 */
final class UploadFilenameGuardTest extends TestCase
{
    // Matches both the bootstrap's wp_get_upload_dir() and the Services
    // namespace stub another test declares.
    private const BASEDIR = 'C:/site/app/public/wp-content/uploads';

    private static function free(): callable
    {
        return static fn (string $name): bool => false;
    }

    public function test_a_name_nothing_holds_is_kept(): void
    {
        $this->assertSame('report.pdf', UploadFilenameGuard::firstFreeName('report.pdf', [], '', ['other.pdf'], self::free()));
    }

    public function test_the_live_case_a_held_pdf_name_moves_to_dash_one(): void
    {
        $held = [
            'on-va-fs_11-26-onramp-valueassure_without-bleed.pdf',
            'on-va-fs_11-26-onramp-valueassure_without-bleed-pdf.jpg',
            'on-va-fs_11-26-onramp-valueassure_without-bleed-pdf-232x300.jpg',
        ];

        $this->assertSame(
            'ON-VA-FS_11-26-OnRamp-ValueAssure_without-bleed-1.pdf',
            UploadFilenameGuard::firstFreeName('ON-VA-FS_11-26-OnRamp-ValueAssure_without-bleed.pdf', [], '', $held, self::free())
        );
    }

    public function test_numbers_already_held_are_skipped(): void
    {
        $this->assertSame('report-3.pdf', UploadFilenameGuard::firstFreeName('report.pdf', [], '', ['report.pdf', 'report-1.pdf', 'report-2.pdf'], self::free()));
    }

    public function test_a_number_wordpress_already_added_is_continued_not_doubled(): void
    {
        // WordPress found report.pdf on disk and chose report-1.pdf.
        $this->assertSame('report-2.pdf', UploadFilenameGuard::firstFreeName('report-1.pdf', [], 1, ['report-1.pdf'], self::free()));
    }

    public function test_a_name_ending_in_a_number_of_its_own_is_numbered_after_it(): void
    {
        $this->assertSame('report-3-1.pdf', UploadFilenameGuard::firstFreeName('report-3.pdf', [], '', ['report-3.pdf'], self::free()));
    }

    public function test_a_held_sub_size_reserves_its_original_name(): void
    {
        // Only a sub-size row is left, but a new photo.jpg would write
        // photo-300x200.jpg over the held one's key.
        $this->assertSame('photo-1.jpg', UploadFilenameGuard::firstFreeName('photo.jpg', [], '', ['photo-300x200.jpg'], self::free()));
        $this->assertSame('photo-1.jpg', UploadFilenameGuard::firstFreeName('photo.jpg', [], '', ['photo-scaled.jpg'], self::free()));
    }

    public function test_a_held_name_in_an_alternate_extension_counts(): void
    {
        // WordPress converts to WebP on upload, so photo.jpg becomes photo.webp.
        $this->assertSame('photo-1.jpg', UploadFilenameGuard::firstFreeName('photo.jpg', ['.webp', '.jpg'], '', ['photo.webp'], self::free()));
    }

    public function test_case_differences_still_count_as_held(): void
    {
        $this->assertSame('Report-1.pdf', UploadFilenameGuard::firstFreeName('Report.pdf', [], '', ['report.pdf'], self::free()));
    }

    public function test_a_numbered_name_taken_on_disk_is_skipped(): void
    {
        $onDisk = static fn (string $name): bool => $name === 'report-1.pdf';

        $this->assertSame('report-2.pdf', UploadFilenameGuard::firstFreeName('report.pdf', [], '', ['report.pdf'], $onDisk));
    }

    public function test_the_first_name_is_not_checked_on_disk_again(): void
    {
        $checked = [];
        $onDisk = static function (string $name) use (&$checked): bool {
            $checked[] = $name;

            return false;
        };

        UploadFilenameGuard::firstFreeName('report.pdf', [], '', ['report.pdf'], $onDisk);

        $this->assertSame(['report-1.pdf'], $checked);
    }

    public function test_relative_dir_inside_at_the_root_and_outside_uploads(): void
    {
        $this->assertSame('2025/12', UploadFilenameGuard::relativeDir(self::BASEDIR . '/2025/12', self::BASEDIR));
        $this->assertSame('2025/12', UploadFilenameGuard::relativeDir('C:\\site\\app\\public\\wp-content\\uploads\\2025\\12', self::BASEDIR . '/'));
        $this->assertSame('', UploadFilenameGuard::relativeDir(self::BASEDIR, self::BASEDIR));
        $this->assertNull(UploadFilenameGuard::relativeDir('C:/site/app/public/wp-content/uploads-old/2025/12', self::BASEDIR));
        $this->assertNull(UploadFilenameGuard::relativeDir('C:/tmp', self::BASEDIR));
        $this->assertNull(UploadFilenameGuard::relativeDir(self::BASEDIR, ''));
    }

    public function test_the_filter_asks_for_held_names_in_the_upload_folder_and_renames(): void
    {
        $wpdb = new FakeWpdb();
        $wpdb->colQueue = [['2025/12/report.pdf', '2025/12/report-pdf.jpg']];
        $GLOBALS['wpdb'] = $wpdb;

        $name = (new UploadFilenameGuard())->filter('report.pdf', '.pdf', self::BASEDIR . '/2025/12');

        $this->assertSame('report-1.pdf', $name);
        $this->assertCount(1, $wpdb->selects);
        $this->assertStringContainsString("LIKE '2025/12/report%'", $wpdb->selects[0]);
        $this->assertStringContainsString("f.status <> 'deleted'", $wpdb->selects[0]);
    }

    public function test_the_filter_leaves_other_folders_and_custom_callbacks_alone(): void
    {
        $wpdb = new FakeWpdb();
        $wpdb->colQueue = [['report.pdf']];
        $GLOBALS['wpdb'] = $wpdb;
        $guard = new UploadFilenameGuard();

        $this->assertSame('report.pdf', $guard->filter('report.pdf', '.pdf', 'C:/tmp'));
        $this->assertSame('report.pdf', $guard->filter('report.pdf', '.pdf', self::BASEDIR, static fn () => 'report.pdf'));
        $this->assertSame([], $wpdb->selects);
    }

    public function test_held_names_skip_subfolders_and_are_lowercased(): void
    {
        $wpdb = new FakeWpdb();
        $wpdb->colQueue = [['2025/12/Report.PDF', '2025/12/report/inner.pdf', '2025/12/report-1.pdf', '2025/12/report-1.pdf']];
        $GLOBALS['wpdb'] = $wpdb;

        $names = (new MediaObjectFileRepository())->heldFilenamesInFolder(3, '2025/12', 'report');

        $this->assertSame(['report.pdf', 'report-1.pdf'], $names);
        $this->assertStringContainsString('o.blog_id = 3', $wpdb->selects[0]);
    }

    public function test_held_names_at_the_uploads_root_have_no_folder_prefix(): void
    {
        $wpdb = new FakeWpdb();
        $wpdb->colQueue = [['report.pdf']];
        $GLOBALS['wpdb'] = $wpdb;

        $this->assertSame(['report.pdf'], (new MediaObjectFileRepository())->heldFilenamesInFolder(3, '', 'report'));
        $this->assertStringContainsString("LIKE 'report%'", $wpdb->selects[0]);
    }

    public function test_like_wildcards_in_the_name_are_escaped(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;

        (new MediaObjectFileRepository())->heldFilenamesInFolder(3, '2025/12', 'on_va');

        $this->assertStringContainsString("LIKE '2025/12/on\\_va%'", $wpdb->selects[0]);
    }
}
