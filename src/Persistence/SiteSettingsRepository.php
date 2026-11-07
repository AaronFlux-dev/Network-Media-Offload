<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Persistence;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads/writes per-site rows. `dedicated_bucket_name`/
 * `dedicated_delivery_domain` are network-admin-only fields (Phase 1);
 * `retention_policy`/`enabled`/`rewrite_embedded_upload_urls` are the
 * site-admin-editable fields Phase 4's per-site screen adds an
 * editing UI for.
 */
final class SiteSettingsRepository
{
    use RepositoryWrites;

    public function get(int $blogId): SiteSettings
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . Tables::siteSettings() . ' WHERE blog_id = %d', $blogId),
            ARRAY_A
        );

        if ($row === null) {
            return new SiteSettings(blogId: $blogId);
        }

        return $this->fromRow($row);
    }

    /**
     * Archived, spam, and deleted sites are excluded — found during a
     * real-world usage audit: the unfiltered call let a network admin
     * assign a dedicated bucket to a site nobody can currently use.
     * (A fully deleted site is handled separately by
     * SiteDeletedSubscriber; this is about sites that still exist but
     * are in one of these disabled states.)
     *
     * @return array<int, SiteSettings> keyed by blog_id, one entry per site on the network.
     */
    public function getAllForNetwork(): array
    {
        $sites = get_sites([
            'fields' => 'ids',
            'number' => 0,
            'archived' => 0,
            'spam' => 0,
            'deleted' => 0,
        ]);

        $result = [];

        foreach ($sites as $blogId) {
            $result[(int) $blogId] = $this->get((int) $blogId);
        }

        return $result;
    }

    public function saveDedicatedBucket(int $blogId, string $bucketName, ?string $deliveryDomain): bool
    {
        // Backed by the table's real UNIQUE KEY blog_id, so a
        // concurrent second save collides and updates instead of
        // racing a SELECT-then-insert-or-update — same fix as
        // NetworkSettingsRepository::save(), see
        // plan/07-OPEN-QUESTIONS.md #38.
        return $this->upsertOnUniqueKey(Tables::siteSettings(), [
            'blog_id' => $blogId,
            'dedicated_bucket_name' => $bucketName,
            'dedicated_delivery_domain' => $deliveryDomain,
            'updated_at' => current_time('mysql'),
        ], ['%d', '%s', '%s', '%s']);
    }

    public function saveSiteAdminSettings(
        int $blogId,
        string $retentionPolicy,
        bool $enabled,
        bool $rewriteEmbeddedUploadUrls
    ): bool {
        return $this->upsertOnUniqueKey(Tables::siteSettings(), [
            'blog_id' => $blogId,
            'retention_policy' => $retentionPolicy,
            'enabled' => $enabled ? 1 : 0,
            'rewrite_embedded_upload_urls' => $rewriteEmbeddedUploadUrls ? 1 : 0,
            'updated_at' => current_time('mysql'),
        ], ['%d', '%s', '%d', '%d', '%s']);
    }

    /**
     * Used only when the site itself has just been deleted
     * (SiteDeletedSubscriber) — this row is this plugin's own
     * bookkeeping for a site that no longer exists.
     */
    public function delete(int $blogId): void
    {
        global $wpdb;

        $wpdb->delete(Tables::siteSettings(), ['blog_id' => $blogId], ['%d']);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fromRow(array $row): SiteSettings
    {
        return new SiteSettings(
            blogId: (int) $row['blog_id'],
            dedicatedBucketName: (string) $row['dedicated_bucket_name'],
            dedicatedDeliveryDomain: $row['dedicated_delivery_domain'] !== null ? (string) $row['dedicated_delivery_domain'] : null,
            retentionPolicy: (string) $row['retention_policy'],
            enabled: (bool) $row['enabled'],
            rewriteEmbeddedUploadUrls: (bool) $row['rewrite_embedded_upload_urls']
        );
    }
}
