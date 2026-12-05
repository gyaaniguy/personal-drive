# Changelog

## [v2.1.0] - 2026-12-05

Large bug-fix release.

### Added
- Cancel queued or in-progress uploads from the upload queue (only from the tab that started them)
- Direct download links for single-file shares (optional password via HTTP Basic auth)

### Fixed
- Uploads: large selections are split into several requests so the server drops no file; files over the server limit show as errors; one failing file no longer hides or drops the rest; uploads survive page navigation and other actions; encrypted uploads go through the queue and ask before replacing duplicates
- Downloads: folder zips stream directly instead of being built in /tmp, with no time limit; unreadable entries are skipped; non-ASCII file names are kept
- Thumbnails: kept by file id so they survive rename and move; a failing or too-large photo no longer stops the batch; folders with spaces or non-ASCII names work; no more endless page reload in tile view
- Search: works within memory on large drives; results stay after an action; the query stays in the search box; empty results are no longer shown as missing
- ReSync: skips unreadable entries instead of failing; works within memory on large drives
- Move and delete: large folders move in chunks inside one transaction; a partly deleted folder keeps its index, shares and favorites
- File names: names with special characters, invisible Unicode characters, or `#` work in move, rename and folder links
- Editor and preview: asks before discarding unsaved changes; refuses to save over non-UTF-8 files and keeps the BOM; overwritten files refresh; text files display correctly
- Shares: guest share page no longer re-renders without end; guest tile view no longer calls the admin thumbnail route; guest thumbnails have their own rate limit
- Setup and Docker: pending migrations run on container start and in setup.sh; a failing chown on the data folder no longer stops the container; API tokens work under Docker; the Caddy proxy is trusted so rate limits work
- Login and settings: only login attempts are throttled; no-auth sessions end once login is enabled; settings stay open after saving the storage path; a notice replaces the blank page on an address that is not secure
- API: pagination links keep the path and query

### Security
- Private files and thumbnails are served as private, no-cache
- Guest share unlock is bound to the share and its password

## [v2.0.0] - 2025-09-13

### Added
- Go-to-folder quick navigation (Ctrl+G): type a folder name to filter and jump to any folder by keyboard
- Password-protected file upload (client-side AES-256 encrypted zip)
- Upload queue with per-upload progress reporting
- Favorites for files and folders, with a dedicated Favorites menu
- Sort by modification date, with selected sort preferences remembered
- Lazy-loaded image, text, and PDF viewers
- HTML viewer
- Audio player
- Audiobook features: save position automatically, multiple rewind buttons
- Two Factor Authentication powered by TOTP protocol (e.g. Google Authenticator)
- No-auth mode
- Support running behind reverse proxies via configurable/optional trusted proxies
- Show total shares count

### Changed
- Streamlined settings for autoplaying media
- Improved responsive mobile layout and drive controls
- Improved setup.sh for better permission handling
- Safer setup: re-running `setup.sh` keeps your `.env` and `APP_KEY`; later `.env` edits apply without clearing caches
- Better error messages for failed move/download and conflict uploads
- Handle too-long path names

### Fixed
- Reliability improvements for uploads, moves, downloads, and storage resync
- Search, move, and resync fixes: favorites and shares survive moves, search no longer breaks in subfolders, awkward file names handled

### Security
- Storage-path and symlink protection, safer file responses, sanitized text content, rate-limited two-factor attempts, and stronger share-access checks

### Testing
- Automated install testing for both the script and Docker install paths, plus a local check script run before every push

## [v1.0.0] - 2025-08-07

### Added
- Initial public release
- Core file management features (upload, download, delete, move, rename)
- File sharing with expiration, password, and custom URLs
- Media player, image viewer, PDF/text preview
- Drag-and-drop support for files/folders
- Admin dashboard
- Docker and manual setup options
- Basic authentication system
- lots more. Please see Readme for full list of features.

### Fixed
- Numerous pre-release bug fixes
- Permissions and upload error handling

### Notes
- Extensive testing with 94% code coverage

### Planned for v2
- Encryption
- Two factor Authentication
- Audiobook support
- Limited upload collaboration
- Preview more file types
- Support running behind reverse proxies. Trust Proxies support

## [v1.0-beta.13] - April 22, 2025

### Added
- Detect not installed application.
- Added Changelog

### Changed
- Improved setup process.
- Minor cleanup tasks.

### Fixed
- Fixed context issue.

---

## [v1.0-beta.12] - Previous Release

### Added
- No cursor for guests in txtviewer.

### Fixed
- Fixed txtviewer issue for shares.
- Resolved backslash issue.
- General bug fixes.
