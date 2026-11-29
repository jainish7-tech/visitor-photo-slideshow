# Visitor Photo Slideshow

A PHP and MySQL web application that allows visitors to upload photos from a phone or computer and display them in a slideshow on a TV or large screen. Visitors can find and delete their own photos, while an operator can review and remove uploaded photos.

**Deployed link:** Not deployed yet. This project is currently documented for local PHP/Apache hosting.

## Website screenshots

The following screenshots show the working PHP web application in page order.

### 1. Photo upload page

Visitors enter their name, optionally provide the last four digits of their phone number, select photos, and accept the required consent statement before sending photos to the display.

![Photo upload page](docs/screenshots/01-upload-page.png)

### 2. Upload successful page

After a successful upload, the application confirms the visitor's name and shows the photo queued for the slideshow. The visitor can add more photos, open the slideshow, or finish.

![Upload successful page](docs/screenshots/02-upload-success.png)

### 3. Find my photos page

Returning visitors can enter the same name and last four phone digits used during upload to find their previously uploaded photos.

![Find my photos page](docs/screenshots/03-my-photos-lookup.png)

### 4. My photos and delete page

After a successful lookup, the visitor can select individual photos or select all photos, delete the selected items, or finish.

![My photos delete page](docs/screenshots/04-my-photos-delete.png)

### 5. Slideshow display page

The display page is designed for a TV or computer screen. When there are no queued photos, it shows a waiting message and the upload page address. Queued photos are displayed when available.

![Slideshow display page](docs/screenshots/05-slideshow-display.png)

### 6. Operator area

The operator area lists uploaded photos with visitor name, upload date/time, file size, and image type. The operator can refresh the list and delete photos.

![Operator area](docs/screenshots/06-operator-area.png)

## How it works

- **Upload page** (`index.php`): visitors enter a name, optionally enter the last four phone digits, choose JPEG, PNG, or WebP photos, and accept the required consent checkbox.
- **Upload processing** (`api/upload.php`): the server validates the visitor information, consent, number and size of files, and actual image content before saving the photos.
- **Slideshow page** (`display.php`): a TV or computer browser opens this page to show queued photos. The page polls the server for the next slideshow job.
- **Returning visitors:** a visitor can be recognized using the same normalized name and last four phone digits. New photos are queued before a limited number of earlier photos.
- **My photos / delete:** visitors can look up their photos and delete selected photos using their name and last four phone digits.
- **Operator area** (`admin.php`): an operator signs in using the configured PIN, views uploaded photos, and deletes inappropriate or unwanted photos.
- **Queue:** slideshow jobs are stored in MySQL, so uploads are queued in database order rather than relying on temporary PHP memory.

## Technology stack

- **PHP 8.1+** for server-side pages and API endpoints
- **MySQL 8+ or MariaDB** for visitors, photo metadata, rate limits, and slideshow queue records
- **PDO** for database access
- **HTML5** for the page structure and forms
- **CSS3** for responsive layout and styling
- **JavaScript** for photo selection, upload interactions, and slideshow polling
- **Apache / XAMPP** for local development and hosting

## Setup and run

### Requirements

- PHP 8.1 or newer
- MySQL 8+ or MariaDB
- Apache web server (XAMPP is suitable for local Windows development)
- PHP extensions: `pdo_mysql`, `fileinfo`, and `mbstring`
- A writable `uploads/` directory

### Local setup using XAMPP

1. Install and open XAMPP.
2. Start **Apache** and **MySQL**.
3. Copy the project folder into the XAMPP web root, usually `C:\xampp\htdocs\`.
4. Copy `config.sample.php` and name the copy `config.php`.
5. Open `config.php` and configure your local database host, database name, username, password, and operator PIN hash.
6. Ensure the `uploads/` folder is writable by the web server. Keep the included `.htaccess` protection file in that folder.
7. If the database is not created automatically, create the database in phpMyAdmin and import `sql/schema.sql`.
8. Open the visitor upload page in a browser:

   `http://localhost/visitor-photo-slideshow/`

9. Open the slideshow page on the TV or display computer:

   `http://localhost/visitor-photo-slideshow/display.php`

10. Open the operator page:

    `http://localhost/visitor-photo-slideshow/admin.php`

> Change the sample operator PIN configuration before using the application outside a local test environment.

## Configuration

The application currently reads settings from `config.php`, which should be created from `config.sample.php`. The `.env.example` file is included as a configuration reference for the assignment; the current PHP code does not automatically load environment variables from it.

Important configuration options include:

| Setting | Purpose |
| --- | --- |
| Database host / port | MySQL server connection |
| Database name | Database used by the application |
| Database username / password | Credentials used by PDO |
| `max_file_mb` | Maximum size allowed for each uploaded photo |
| `max_files` | Maximum number of photos in one upload |
| `max_prior_slides` | Maximum number of earlier photos replayed for a returning visitor |
| `retention_days` | Photo retention period; `0` disables retention cleanup |
| `slide_duration_ms` | Time each photo is shown on the display |
| `poll_interval_ms` | Interval used by the display to check for queued photos |

PHP's own `upload_max_filesize` and `post_max_size` settings must also allow the configured upload sizes.

## Database

The database schema is available in [`sql/schema.sql`](sql/schema.sql).

The main tables are:

| Table | Purpose |
| --- | --- |
| `visitors` | Stores visitor name, matching information, and consent details |
| `photos` | Stores photo metadata and the associated visitor |
| `jobs` | Stores slideshow queue jobs and photo ID lists |
| `rate_limits` | Stores request rate-limit information |

## API endpoints

| Endpoint | Method | Purpose |
| --- | --- | --- |
| `api/upload.php` | POST | Validate and save visitor photo uploads |
| `api/feed.php` | GET | Return the next pending slideshow job |
| `api/advance.php` | POST | Mark a slideshow job as completed |
| `api/file.php` | GET | Serve an uploaded image through the application |
| `api/my-photos.php` | POST / DELETE | Find visitor photos or delete selected photos |
| `api/admin-login.php` | POST | Authenticate the operator |
| `api/admin-logout.php` | POST | End the operator session |
| `api/admin-photos.php` | GET / DELETE | List or delete photos from the operator area |

## Tests

See [`TESTING.md`](TESTING.md) for the manual test plan. The test cases cover:

- Upload page and required visitor details
- Missing consent and invalid form data
- Valid JPEG, PNG, and WebP uploads
- Invalid image content and file-size limits
- Slideshow queue and display behavior
- Returning visitor photo replay
- Visitor photo lookup and deletion
- Operator login and photo moderation
- Concurrent uploads and mobile layout

The test plan is a checklist. Record the actual results after running each test on your local server; do not mark tests as passed before executing them.

## Project documentation

- [`ASSUMPTIONS.md`](ASSUMPTIONS.md) — assumptions and implementation decisions
- [`ARCHITECTURE.md`](ARCHITECTURE.md) — application architecture, request flow, and database design
- [`AI_LOG.md`](AI_LOG.md) — AI interaction notes and development verification
- [`TESTING.md`](TESTING.md) — manual test cases and results template

## Privacy and security notes

- Consent is required before a visitor can upload photos.
- Uploaded files are checked on the server; browser file selection alone is not trusted.
- Photo files use random filenames rather than visitor names.
- Visitor photo lookup uses a name and last four phone digits. This is a convenience matching method, not strong authentication.
- Operator access is protected by a PIN.
- Use HTTPS for a public deployment and configure an appropriate photo retention period.
- Do not commit real visitor photos, database passwords, or production credentials to a public repository.

## Limitations

- The application uses name plus last four phone digits to identify returning visitors; this should not be treated as secure account authentication.
- The slideshow display is intended to be consumed by one display browser at a time.
- The project has not been deployed to a public hosting URL yet.
