<?php
/**
 * ZipStreamer — dependency-free streaming ZIP writer for PHP.
 *
 * Writes ZIP archives entry by entry, straight to a file or stream, without
 * holding the archive (or any single file) in memory. Each file is read in
 * 8 KiB chunks, CRC32 is computed incrementally, and Deflate compression
 * streams through zlib — so multi-gigabyte backups and downloads stay at
 * constant memory.
 *
 * Format notes:
 * - Local headers use bit 3 (data descriptor), so CRC/sizes are written
 *   after the data — the only way to stream without seeking.
 * - Bit 11 (UTF-8 names) is set; entry names are validated (no absolute
 *   paths, no ".." segments, no NUL bytes).
 * - Standard ZIP (32-bit sizes): single entries must stay under 4 GiB.
 *   ZIP64 is intentionally out of scope.
 *
 * @author Azan Umer
 * @license MIT
 */

declare(strict_types=1);

namespace Azanumer\ZipStreamer;

use InvalidArgumentException;
use RuntimeException;

final class ZipStreamer
{
    public const METHOD_STORE   = 0;
    public const METHOD_DEFLATE = 8;

    private const SIG_LOCAL_HEADER  = 0x04034B50;
    private const SIG_DATA_DESCRIPTOR = 0x08074B50;
    private const SIG_CENTRAL_HEADER = 0x02014B50;
    private const SIG_END_OF_CENTRAL = 0x06054B50;

    /** @var resource */
    private $out;

    /** @var bool True when we opened the path ourselves (so we close it). */
    private $ownsHandle = false;

    /** @var array<int, array<string, mixed>> Central-directory entries. */
    private $entries = [];

    /** @var int Bytes written so far (== next local-header offset). */
    private $offset = 0;

    /** @var bool */
    private $finished = false;

    /**
     * @param resource|string $output Writable stream resource, or a file path
     *                                to create (overwritten if it exists).
     */
    public function __construct($output)
    {
        if (is_string($output)) {
            $handle = fopen($output, 'wb');
            if ($handle === false) {
                throw new RuntimeException('Cannot open output file: ' . $output);
            }
            $this->out        = $handle;
            $this->ownsHandle = true;
        } elseif (is_resource($output)) {
            $this->out = $output;
        } else {
            throw new InvalidArgumentException('Output must be a stream resource or a file path.');
        }
    }

    /**
     * Add a file from disk, streamed in chunks.
     *
     * @param string $localName Path inside the archive (e.g. "backup/db.sql").
     * @param string $path      Filesystem path to read.
     * @param int    $method    METHOD_STORE or METHOD_DEFLATE.
     */
    public function addFile(string $localName, string $path, int $method = self::METHOD_DEFLATE): void
    {
        $this->assertOpen();
        $localName = self::cleanName($localName);
        $method    = $this->resolveMethod($method);

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot open file: ' . $path);
        }

        // Fail fast on files the 32-bit ZIP format cannot hold.
        $size = filesize($path);
        if ($size !== false && $size > 0xFFFFFFFF) {
            fclose($handle);
            throw new RuntimeException('File exceeds the 4 GiB ZIP32 limit: ' . $path);
        }

        $mtime = filemtime($path);
        $mtime = $mtime === false ? time() : $mtime;

        try {
            $this->addStream($localName, $handle, $method, $mtime);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Add an entry from a string already in memory.
     *
     * @param string $localName Path inside the archive.
     * @param string $data      Entry contents.
     * @param int    $method    METHOD_STORE or METHOD_DEFLATE.
     */
    public function addFromString(string $localName, string $data, int $method = self::METHOD_DEFLATE): void
    {
        $this->assertOpen();
        $localName = self::cleanName($localName);
        $method    = $this->resolveMethod($method);

        $crc          = hexdec(hash('crc32b', $data));
        $uncompressed = strlen($data);
        $compressed   = $method === self::METHOD_DEFLATE ? gzdeflate($data) : $data;

        if ($compressed === false) {
            throw new RuntimeException('Deflate failed for entry: ' . $localName);
        }

        [$dosTime, $dosDate] = self::dosDateTime(time());
        $headerOffset        = $this->writeLocalHeader($localName, $method, $dosTime, $dosDate);

        $this->write($compressed);
        $compressedSize = strlen($compressed);

        $this->writeDataDescriptor($crc, $compressedSize, $uncompressed);
        $this->recordEntry($localName, $method, $dosTime, $dosDate, $crc, $compressedSize, $uncompressed, $headerOffset);
    }

    /**
     * Write the central directory + end-of-central-directory record.
     * Idempotent: calling it twice is a no-op. Closes the file handle
     * when this object opened it.
     */
    public function finish(): void
    {
        if ($this->finished) {
            return;
        }

        $cdOffset = $this->offset;

        foreach ($this->entries as $entry) {
            $name = $entry['name'];
            $this->write(pack(
                'VvvvvvvVVVvvvvvVV',
                self::SIG_CENTRAL_HEADER,
                20, // version made by (0x14 = 2.0, MS-DOS)
                $entry['version_needed'],
                $entry['flags'],
                $entry['method'],
                $entry['time'],
                $entry['date'],
                $entry['crc'],
                $entry['compressed'],
                $entry['uncompressed'],
                strlen($name),
                0, // extra length
                0, // comment length
                0, // disk number start
                0, // internal attributes
                0, // external attributes
                $entry['offset']
            ));
            $this->write($name);
        }

        $cdSize = $this->offset - $cdOffset;
        $count  = count($this->entries);

        $this->write(pack(
            'VvvvvVVv',
            self::SIG_END_OF_CENTRAL,
            0, // disk number
            0, // central-directory start disk
            $count,
            $count,
            $cdSize,
            $cdOffset,
            0  // comment length
        ));

        $this->finished = true;

        if ($this->ownsHandle) {
            fclose($this->out);
        }
    }

    /** Entry list: name, method, crc, compressed/uncompressed sizes. */
    public function entries(): array
    {
        return $this->entries;
    }

    public function __destruct()
    {
        // Never leave a truncated archive behind silently: if the caller
        // forgot finish(), still close our own handle (the file will be
        // incomplete, which is visible — not a silent success).
        if ($this->ownsHandle && is_resource($this->out)) {
            fclose($this->out);
        }
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function assertOpen(): void
    {
        if ($this->finished) {
            throw new RuntimeException('Cannot add entries after finish().');
        }
    }

    private function resolveMethod(int $method): int
    {
        if ($method !== self::METHOD_STORE && $method !== self::METHOD_DEFLATE) {
            throw new InvalidArgumentException('Unknown compression method: ' . $method);
        }

        if ($method === self::METHOD_DEFLATE && !function_exists('deflate_init')) {
            throw new RuntimeException('zlib is required for DEFLATE entries (use METHOD_STORE without it).');
        }

        return $method;
    }

    /**
     * Stream one entry from an open readable handle.
     *
     * @param resource $handle
     */
    private function addStream(string $localName, $handle, int $method, int $mtime): void
    {
        [$dosTime, $dosDate] = self::dosDateTime($mtime);
        $headerOffset        = $this->writeLocalHeader($localName, $method, $dosTime, $dosDate);

        $crcContext = hash_init('crc32b');
        $deflate    = $method === self::METHOD_DEFLATE
            ? deflate_init(ZLIB_ENCODING_RAW)
            : null;

        $compressedSize   = 0;
        $uncompressedSize = 0;

        while (!feof($handle)) {
            $chunk = fread($handle, 8192);
            if ($chunk === false) {
                throw new RuntimeException('Read failed while adding: ' . $localName);
            }
            if ($chunk === '') {
                continue;
            }

            hash_update($crcContext, $chunk);
            $uncompressedSize += strlen($chunk);

            if ($deflate !== null) {
                $out = deflate_add($deflate, $chunk, ZLIB_NO_FLUSH);
                if ($out === false) {
                    throw new RuntimeException('Deflate failed for entry: ' . $localName);
                }
            } else {
                $out = $chunk;
            }

            $this->write($out);
            $compressedSize += strlen($out);
        }

        if ($deflate !== null) {
            $tail = deflate_add($deflate, '', ZLIB_FINISH);
            if ($tail === false) {
                throw new RuntimeException('Deflate failed for entry: ' . $localName);
            }
            $this->write($tail);
            $compressedSize += strlen($tail);
        }

        $crc = hexdec(hash_final($crcContext));

        $this->writeDataDescriptor($crc, $compressedSize, $uncompressedSize);
        $this->recordEntry($localName, $method, $dosTime, $dosDate, $crc, $compressedSize, $uncompressedSize, $headerOffset);
    }

    private function writeLocalHeader(string $localName, int $method, int $dosTime, int $dosDate): int
    {
        $offset = $this->offset;

        $this->write(pack(
            'VvvvvvVVVvv',
            self::SIG_LOCAL_HEADER,
            $method === self::METHOD_DEFLATE ? 20 : 10, // version needed
            0x0808, // flags: bit 3 data descriptor + bit 11 UTF-8 names
            $method,
            $dosTime,
            $dosDate,
            0, // crc (in descriptor)
            0, // compressed size (in descriptor)
            0, // uncompressed size (in descriptor)
            strlen($localName),
            0  // extra length
        ));
        $this->write($localName);

        return $offset;
    }

    private function writeDataDescriptor(int $crc, int $compressedSize, int $uncompressedSize): void
    {
        $this->write(pack('VVVV', self::SIG_DATA_DESCRIPTOR, $crc, $compressedSize, $uncompressedSize));
    }

    private function recordEntry(
        string $name,
        int $method,
        int $dosTime,
        int $dosDate,
        int $crc,
        int $compressedSize,
        int $uncompressedSize,
        int $offset
    ): void {
        if ($compressedSize > 0xFFFFFFFF || $uncompressedSize > 0xFFFFFFFF) {
            throw new RuntimeException('Entry exceeds the 4 GiB ZIP32 limit: ' . $name);
        }

        $this->entries[] = [
            'name'           => $name,
            'method'         => $method,
            'version_needed' => $method === self::METHOD_DEFLATE ? 20 : 10,
            'flags'          => 0x0808,
            'time'           => $dosTime,
            'date'           => $dosDate,
            'crc'            => $crc,
            'compressed'     => $compressedSize,
            'uncompressed'   => $uncompressedSize,
            'offset'         => $offset,
        ];
    }

    private function write(string $bytes): void
    {
        $length = strlen($bytes);
        if ($length === 0) {
            return;
        }

        $written = fwrite($this->out, $bytes);
        if ($written === false || $written !== $length) {
            throw new RuntimeException('Write failed after ' . $this->offset . ' bytes.');
        }

        $this->offset += $length;
    }

    /**
     * Validate/normalise an archive entry name.
     * Backslashes become slashes; absolute paths, ".." segments and
     * NUL bytes are rejected (path traversal in the archive).
     */
    private static function cleanName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = ltrim($name, '/');

        if ($name === '' || strpos($name, "\0") !== false) {
            throw new InvalidArgumentException('Entry name must not be empty or contain NUL bytes.');
        }

        foreach (explode('/', $name) as $part) {
            if ($part === '..') {
                throw new InvalidArgumentException('Entry name must not contain ".." segments: ' . $name);
            }
        }

        if (strlen($name) > 0xFFFF) {
            throw new InvalidArgumentException('Entry name exceeds 65535 bytes.');
        }

        return $name;
    }

    /** Convert a Unix timestamp to DOS date/time fields (clamped to 1980). */
    private static function dosDateTime(int $timestamp): array
    {
        $year = (int) date('Y', $timestamp);
        if ($year < 1980) {
            $year = 1980;
        }

        $time = ((int) date('H', $timestamp) << 11)
            | ((int) date('i', $timestamp) << 5)
            | ((int) ((int) date('s', $timestamp) / 2));

        $date = (($year - 1980) << 9)
            | ((int) date('m', $timestamp) << 5)
            | (int) date('d', $timestamp);

        return [$time, $date];
    }
}
