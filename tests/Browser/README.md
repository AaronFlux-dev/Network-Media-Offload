# Browser test

Drives the recovery and ownership screens
(`plan/12-STAGING-AND-DISASTER-RECOVERY.md` Parts A and B) in the
installed Google Chrome, logged in as a real super admin:

- Saving settings and uploading through Media > Add New.
- Process queue now and Back up now.
- A file deleted in the DigitalOcean dashboard, recovered by "Audit all
  sites using this bucket".
- A different file at the key, then "Restore from backup" with its
  confirmation.
- Claiming, silent adoption, a simulated staging push through to "Mark
  this database as current", and a staging copy.
- Phone width, and no JavaScript or HTTP errors.

It uses `playwright-core` with the system Chrome (no browser download),
and WP-CLI through LocalWP for the steps a browser can't do
(`steps.php`).

```
cd tests/Browser
npm install
node browser-test.js --site=spaces-sync --url=http://spaces-sync.local --source=spacestest --backup=nmo-test-backup-20261028
```

- **Buckets:** both must be empty throwaway buckets. The source bucket
  must be the one site 1 pushes to. Never use production buckets.
- **The site must own its buckets** ("This install" on the network
  screen). The test unclaims and claims again, and puts everything back
  afterwards: settings, ownership records, the uploaded attachment, and
  both buckets emptied.
- **Leftovers:** `state.json` (the snapshot) and `shots/` (screenshots)
  are git-ignored. If a run is killed, run
  `wp eval-file tests/Browser/steps.php step=cleanup source=... backup=...`
  to put the site back from `state.json`.
