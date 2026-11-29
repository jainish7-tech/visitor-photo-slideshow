# Assumptions

Every gap in the project brief that the implementation fills, the option chosen, and why. These points describe the supplied PHP project as implemented; they are not additional guarantees.

## Setting and deployment

1. **The application runs as a PHP website.** It uses PHP 8.1 or later, MySQL/MariaDB, Apache (as supplied by XAMPP), and plain HTML, CSS and JavaScript. It does not require a PHP framework or Composer.
2. **The visitor kiosk is a browser page at `index.php`.** Visitors use the page to select and upload photos, view the upload result, and look up or delete their own photos.
3. **The slideshow is a separate browser page at `display.php`.** It is intended to run full-screen on a TV or computer. The display polls the PHP API for the next queued job; it does not use a persistent server-push connection.
4. **The operator area is a separate page at `admin.php`.** The page shell is public, but its photo-management API requires an operator session established with a PIN.
5. **One shared MySQL database and one uploads directory are used.** The schema contains one shared queue (`jobs`); the project does not implement separate queues for multiple venues or rooms.
6. **The supplied setup target is a local XAMPP installation.** The project can be copied under `htdocs`; production hosting, domain configuration, backups and HTTPS termination are deployment responsibilities.

## Visitor identity and consent

7. **A returning visitor is matched by normalized name plus optional last four phone digits.** The name is trimmed, whitespace is collapsed and matching is case-normalized. If the visitor leaves the digits blank, that upload is treated as a new visitor and cannot be matched later through the self-service lookup.
8. **The last four digits are optional for uploads but required for looking up or deleting photos.** This makes the visitor experience simpler for first-time uploads, but means visitors who omit the digits cannot retrieve their earlier photos through the kiosk.
9. **Name plus last four digits is a convenience identifier, not strong authentication.** Anyone who knows both can find and delete the matching visitor's photos. Lookup and delete requests are rate-limited to reduce guessing, but the identifier is not equivalent to a verified account.
10. **A matching visitor record is reused.** On a returning upload, the existing visitor's `last_seen_at` is updated. The implementation does not create a new visitor record for each returning upload.
11. **Consent is required on every upload.** The browser requires the checkbox and `api/upload.php` independently rejects the request unless `consent` is exactly `true`. The database records the visitor's consent flag and first consent timestamp; it does not store a separate consent timestamp on every photo.
12. **The consent wording states that photos are displayed and stored and can be deleted.** The current wording does not explicitly state that every person appearing in a group photo has consented; venues should address that operationally if needed.

## Slideshow and queue behaviour

13. **Each successful upload creates one queue job.** The job is stored in the MySQL `jobs` table because PHP requests do not share in-memory state between page/API requests.
14. **Newly uploaded photos play first, followed by selected earlier photos.** The earlier photos are the visitor's most recent prior photos, capped by `max_prior_slides` (default 30), arranged oldest-to-newest within that selected set.
15. **The slide duration is fixed for all photos in a job.** It is configured by `slide_duration_ms` (default 5,000 milliseconds).
16. **The display polls for work.** `display.js` requests `api/feed.php` at the configured `poll_interval_ms` (default 3,000 milliseconds), plays the returned job, and calls `api/advance.php` when finished. This is polling, not WebSockets or Server-Sent Events.
17. **Jobs are processed FIFO by their auto-increment sequence.** A job is marked complete when the display advances. The advance operation is idempotent, so repeating it does not complete a job twice.
18. **Old pending jobs are discarded as stale.** When the feed is requested, jobs older than `queue_stale_minutes` (default 30) are marked completed. The project does not promise that a queued job will remain pending indefinitely.
19. **An empty queue produces an idle display.** The display page shows a waiting message and the kiosk address rather than replaying the entire photo library.
20. **The display endpoint is intentionally unauthenticated.** The TV can request the feed and image files without entering a key or PIN. Anyone who can reach the application and discover the relevant URLs may be able to view photos while they remain stored; network access should therefore be restricted appropriately for the venue.
21. **There is no real-time multi-display synchronization guarantee.** Displays poll the same database queue, but the implementation is designed around a single display consuming and advancing the shared FIFO queue. Multiple displays could race to read/advance the same job.

## Uploads and file storage

22. **Accepted image formats are JPEG, PNG and WebP.** The browser file picker advertises those types, and the server independently checks the detected MIME type with PHP Fileinfo and verifies that the file can be read as an image.
23. **The default maximum is 10 MB per photo and 10 photos per upload.** These application limits are also subject to PHP's `upload_max_filesize` and `post_max_size` settings.
24. **The application stores uploaded files under random UUID-based filenames.** The original visitor name is not used in a stored filename. Image bytes are stored in `uploads/`; MySQL stores the filename, MIME type, byte count, visitor relationship and upload timestamp.
25. **The supplied PHP implementation does not re-encode or resize images.** It checks the actual file type and image readability, then moves the uploaded file into the uploads directory. Therefore the original image dimensions and metadata may remain present.
26. **Uploads are saved to disk before their database metadata is committed.** If the database operation fails, the PHP service attempts to remove the files it just wrote. The database transaction protects the related visitor/photo/job rows, while filesystem operations are handled separately.
27. **The upload is treated as a single batch for validation.** If a file in the batch fails validation, the request is rejected before the batch is moved into permanent storage.
28. **The project does not convert HEIC images.** Visitors need to select a supported JPEG, PNG or WebP file.

## Privacy, security and retention

29. **The uploads directory is intended not to be directly browsable.** `.htaccess` blocks direct web access to protected project areas; photos are served through `api/file.php` using opaque UUID filenames.
30. **Image URLs use opaque filenames, not visitor names.** The file endpoint validates the UUID-and-extension format before reading a file from the uploads directory.
31. **The visitor self-service endpoint is rate-limited.** Lookup/delete attempts are limited to 20 per 15 minutes per client IP. The operator PIN endpoint is limited to 5 failed attempts per 15 minutes per client IP.
32. **The operator signs in with a PIN.** The PIN is verified using PHP `password_verify`; successful login creates a session cookie marked HttpOnly and SameSite=Strict, and Secure when HTTPS is detected. The default sample configuration uses the demo PIN `1234`, which must be changed before real use.
33. **State-changing API requests use an XHR header check.** Upload, delete and operator state-changing endpoints require `X-Requested-With: fetch` as a basic cross-site request guard.
34. **Visitors can delete selected photos using their name and last four digits.** The operator can also delete individual photos. When a visitor's last photo is deleted, the associated visitor row is removed.
35. **Automatic retention is enabled by default.** Photos older than `retention_days` (default 30) and idle visitor records without photos are purged. Cleanup is triggered probabilistically during upload requests; it is not a scheduled cron task.
36. **There is no moderation/approval queue.** Valid uploads are added to the slideshow queue automatically. The operator area can review and delete stored photos, but it is not an approval gate before display.
37. **No separate audit log or backup system is included.** Database and uploaded-photo backups must be arranged by the operator or hosting environment.
38. **The project stores personal information.** Visitor display name and optional last four phone digits are held in the database. Operators should limit access to the host/database and apply an appropriate privacy notice and retention policy.

## Configuration defaults

| Setting | Default | Purpose |
|---|---:|---|
| `max_file_mb` | 10 | Maximum size of each photo |
| `max_files` | 10 | Maximum number of photos per upload |
| `max_prior_slides` | 30 | Earlier photos replayed with a new upload |
| `retention_days` | 30 | Age after which photos/idle visitors are purged; `0` keeps indefinitely |
| `queue_stale_minutes` | 30 | Age after which pending jobs are dropped |
| `slide_duration_ms` | 5000 | Duration of each slide |
| `poll_interval_ms` | 3000 | Display polling interval |
| `session_hours` | 8 | Operator session lifetime |
