<?php
/**
 * ZipStreamer demo — run from the repo root:
 *
 *   php examples/zip-example.php
 *
 * Creates example.zip next to this file, then lists its entries.
 */

declare(strict_types=1);

require __DIR__ . '/../src/ZipStreamer.php';

use Azanumer\ZipStreamer\ZipStreamer;

$out = __DIR__ . '/example.zip';

$zip = new ZipStreamer($out);
$zip->addFromString('hello.txt', "Hello from ZipStreamer!\nBuilt at " . date('c') . "\n");
$zip->addFromString('data/empty.txt', '');
$zip->addFile('README.md', __DIR__ . '/../README.md');
$zip->addFile('docs/manual.txt', __DIR__ . '/../README.md', ZipStreamer::METHOD_STORE);
$zip->finish();

printf("Wrote %s (%d bytes)\n", $out, filesize($out));
foreach ($zip->entries() as $entry) {
    printf(
        "  %-22s method=%s crc=%08x %d -> %d bytes\n",
        $entry['name'],
        $entry['method'] === ZipStreamer::METHOD_DEFLATE ? 'deflate' : 'store',
        $entry['crc'],
        $entry['uncompressed'],
        $entry['compressed']
    );
}

// Streaming straight to the browser (download) works the same way:
//   $zip = new ZipStreamer(fopen('php://output', 'wb'));
