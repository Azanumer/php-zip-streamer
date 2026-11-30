# php-zip-streamer

Dependency-free streaming ZIP writer for PHP. Writes archives entry by
entry, straight to a file or stream, without holding the archive (or any
single file) in memory — so multi-gigabyte backups and downloads stay at
constant memory.

## Features

- `addFile()` — streams a file from disk in 8 KiB chunks, CRC32 computed
  incrementally, Deflate streamed through zlib.
- `addFromString()` — adds in-memory content (still written with a data
  descriptor, like a streamed entry).
- **Streaming ZIP layout** — local headers use bit 3 (data descriptor), so
  CRC/sizes are written after the data; no seeking, no temp files.
- **Safe entry names** — backslashes normalised, absolute paths, `..`
  segments and NUL bytes rejected.
- `finish()` writes the central directory + end-of-central-directory
  record; `entries()` lists what was written.

## Usage

```php
require 'src/ZipStreamer.php';

use Azanumer\ZipStreamer\ZipStreamer;

// To a file:
$zip = new ZipStreamer('/tmp/backup.zip');
$zip->addFile('db.sql', '/var/backups/db.sql');
$zip->addFromString('notes.txt', "Backed up " . date('c'));
$zip->finish();

// Straight to the browser (download):
$zip = new ZipStreamer(fopen('php://output', 'wb'));
```

See [examples/zip-example.php](examples/zip-example.php) for a runnable demo.

## Limits

- Standard ZIP (32-bit sizes): a single entry must stay under 4 GiB.
  ZIP64 is intentionally out of scope.

## Requirements

- PHP 7.4+ (zlib required for DEFLATE; `METHOD_STORE` works without it)

## License

MIT — see [LICENSE](LICENSE).
