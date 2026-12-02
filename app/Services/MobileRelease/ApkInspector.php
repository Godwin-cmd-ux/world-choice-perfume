<?php

namespace App\Services\MobileRelease;

/**
 * Reads the identity a signed APK actually carries.
 *
 * The upload endpoint must not trust the metadata GitHub Actions sends: the
 * binary is inspected server-side, so an APK built for another application, or
 * built with a versionCode that does not match the registered version, is
 * refused before it is stored.
 *
 * No PHP zip extension is required — the archive's central directory is read
 * directly and entries are inflated with zlib — because the production host
 * does not guarantee ext-zip. The AndroidManifest.xml inside an APK is binary
 * XML, so the parser below walks the compiled chunks (string pool, resource
 * map, start elements) the same way the Android toolchain's aapt does.
 *
 * The signing certificate comes from the APK's v1 (JAR) signature block when
 * one is present; APKs signed only with the v2/v3 scheme have no such block, so
 * that fingerprint is reported as null and the caller falls back to the pinned
 * MOBILE_APK_CERT_SHA256 value (and, at install time, Android's own signature
 * check, which is the authority no server can replace).
 */
final class ApkInspector
{
    private const CHUNK_STRING_POOL = 0x0001;

    private const CHUNK_RESOURCE_MAP = 0x0180;

    private const CHUNK_START_ELEMENT = 0x0102;

    private const TYPE_STRING = 0x03;

    private const TYPE_INT_DEC = 0x10;

    private const TYPE_INT_HEX = 0x11;

    /** Guards against a decompression bomb in a hostile upload. */
    private const MAX_MANIFEST_BYTES = 8 * 1024 * 1024;

    /**
     * @return array{
     *     package: string|null,
     *     version_code: int|null,
     *     version_name: string|null,
     *     cert_sha256: string|null,
     *     error: string|null
     * }
     */
    public function inspect(string $absolutePath): array
    {
        $result = [
            'package' => null,
            'version_code' => null,
            'version_name' => null,
            'cert_sha256' => null,
            'error' => null,
        ];

        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return array_merge($result, ['error' => 'The uploaded file could not be read.']);
        }

        $handle = fopen($absolutePath, 'rb');

        if ($handle === false) {
            return array_merge($result, ['error' => 'The uploaded file could not be opened.']);
        }

        try {
            $manifest = $this->readEntry($handle, 'AndroidManifest.xml');

            if ($manifest === null) {
                return array_merge($result, ['error' => 'The file is not an Android package: AndroidManifest.xml is missing.']);
            }

            $parsed = $this->parseManifest($manifest);

            if ($parsed['package'] === null) {
                return array_merge($result, ['error' => 'The AndroidManifest.xml could not be parsed.']);
            }

            $result['package'] = $parsed['package'];
            $result['version_code'] = $parsed['version_code'];
            $result['version_name'] = $parsed['version_name'];

            $cert = $this->readEntry($handle, null, '/^META-INF\/[^\/]+\.(RSA|DSA|EC)$/i');

            if ($cert !== null) {
                $result['cert_sha256'] = $this->certificateFingerprint($cert);
            }
        } catch (\Throwable $e) {
            return array_merge($result, ['error' => 'The file could not be inspected as an Android package.']);
        } finally {
            fclose($handle);
        }

        return $result;
    }

    /**
     * SHA-256 of the signing certificate, uppercase hex without separators.
     *
     * @return array{package: string|null, version_code: int|null, version_name: string|null}
     */
    public function parseManifest(string $xml): array
    {
        $length = strlen($xml);
        $offset = 0;

        /** @var array<int, string> $strings */
        $strings = [];
        /** @var array<int, int> $resourceMap */
        $resourceMap = [];

        while ($offset + 8 <= $length) {
            $header = unpack('vtype/vheaderSize/Vsize', substr($xml, $offset, 8));

            if ($header === false) {
                break;
            }

            $type = $header['type'];
            $headerSize = $header['headerSize'];
            $chunkSize = $header['size'];

            if ($chunkSize < 8 || $offset + $chunkSize > $length || $headerSize < 8 || $headerSize > $chunkSize) {
                break;
            }

            $chunk = substr($xml, $offset, $chunkSize);

            if ($type === self::CHUNK_STRING_POOL) {
                $strings = $this->parseStringPool($chunk, $headerSize);
            } elseif ($type === self::CHUNK_RESOURCE_MAP) {
                $count = intdiv($chunkSize - $headerSize, 4);
                for ($i = 0; $i < $count; $i++) {
                    $resourceMap[$i] = unpack('V', substr($chunk, $headerSize + $i * 4, 4))[1];
                }
            } elseif ($type === self::CHUNK_START_ELEMENT) {
                $element = $this->parseStartElement($chunk, $headerSize, $strings, $resourceMap);

                if ($element !== null && $element['name'] === 'manifest') {
                    return [
                        'package' => $element['package'],
                        'version_code' => $element['version_code'],
                        'version_name' => $element['version_name'],
                    ];
                }
            }

            $offset += $chunkSize;
        }

        return ['package' => null, 'version_code' => null, 'version_name' => null];
    }

    /**
     * @return array<int, string>
     */
    private function parseStringPool(string $chunk, int $headerSize): array
    {
        if (strlen($chunk) < 28) {
            return [];
        }

        $stringCount = unpack('V', substr($chunk, 8, 4))[1];
        $flags = unpack('V', substr($chunk, 16, 4))[1];
        $stringsStart = unpack('V', substr($chunk, 20, 4))[1];
        $isUtf8 = ($flags & 0x0100) !== 0;

        $strings = [];
        $limit = min($stringCount, 20000);

        for ($index = 0; $index < $limit; $index++) {
            $position = $headerSize + $index * 4;

            if ($position + 4 > strlen($chunk)) {
                break;
            }

            $stringOffset = unpack('V', substr($chunk, $position, 4))[1];
            $cursor = $stringsStart + $stringOffset;

            if ($cursor >= strlen($chunk)) {
                continue;
            }

            if ($isUtf8) {
                [, $cursor] = $this->readUtf8Length($chunk, $cursor);   // character count
                [$byteLength, $cursor] = $this->readUtf8Length($chunk, $cursor);
                $strings[$index] = substr($chunk, $cursor, $byteLength);
            } else {
                [$characterCount, $cursor] = $this->readUtf16Length($chunk, $cursor);
                $strings[$index] = $this->utf16ToUtf8(substr($chunk, $cursor, $characterCount * 2));
            }
        }

        return $strings;
    }

    /**
     * @param  array<int, string>  $strings
     * @param  array<int, int>  $resourceMap
     * @return array{name: string, package: string|null, version_code: int|null, version_name: string|null}|null
     */
    private function parseStartElement(string $chunk, int $headerSize, array $strings, array $resourceMap): ?array
    {
        $position = $headerSize + 8; // skip ns + name before the attribute ext

        if ($position + 12 > strlen($chunk)) {
            return null;
        }

        $nameIndex = unpack('V', substr($chunk, $headerSize + 4, 4))[1];
        $attributeStart = unpack('v', substr($chunk, $headerSize + 8, 2))[1];
        $attributeSize = unpack('v', substr($chunk, $headerSize + 10, 2))[1];
        $attributeCount = unpack('v', substr($chunk, $headerSize + 12, 2))[1];

        $elementName = $strings[$nameIndex] ?? '';

        $package = null;
        $versionCode = null;
        $versionName = null;

        $attributesBase = $headerSize + $attributeStart;
        $attributeSize = $attributeSize >= 20 ? $attributeSize : 20;

        for ($i = 0; $i < $attributeCount; $i++) {
            $attributePosition = $attributesBase + $i * $attributeSize;

            if ($attributePosition + 20 > strlen($chunk)) {
                break;
            }

            $attribute = substr($chunk, $attributePosition, 20);
            $attributeNameIndex = unpack('V', substr($attribute, 4, 4))[1];
            $rawValue = unpack('V', substr($attribute, 8, 4))[1];
            $dataType = ord($attribute[15]);
            $data = unpack('V', substr($attribute, 16, 4))[1];

            $name = $strings[$attributeNameIndex] ?? '';
            $resourceId = $resourceMap[$attributeNameIndex] ?? null;

            if ($name === 'package' && $dataType === self::TYPE_STRING) {
                $package = $strings[$data] ?? ($rawValue !== 0xFFFFFFFF ? ($strings[$rawValue] ?? null) : null);
            } elseif (($name === 'versionCode' || $resourceId === 0x0101021B)
                && ($dataType === self::TYPE_INT_DEC || $dataType === self::TYPE_INT_HEX)) {
                $versionCode = (int) $data;
            } elseif (($name === 'versionName' || $resourceId === 0x0101021C) && $dataType === self::TYPE_STRING) {
                $versionName = $strings[$data] ?? null;
            }
        }

        return [
            'name' => $elementName,
            'package' => $package,
            'version_code' => $versionCode,
            'version_name' => $versionName,
        ];
    }

    /** @return array{0: int, 1: int} */
    private function readUtf8Length(string $chunk, int $position): array
    {
        $first = ord($chunk[$position] ?? "\0");

        if (($first & 0x80) !== 0) {
            $second = ord($chunk[$position + 1] ?? "\0");

            return [(($first & 0x7F) << 8) | $second, $position + 2];
        }

        return [$first, $position + 1];
    }

    /** @return array{0: int, 1: int} */
    private function readUtf16Length(string $chunk, int $position): array
    {
        $first = unpack('v', substr($chunk, $position, 2))[1] ?? 0;

        if (($first & 0x8000) !== 0) {
            $second = unpack('v', substr($chunk, $position + 2, 2))[1] ?? 0;

            return [(($first & 0x7FFF) << 16) | $second, $position + 4];
        }

        return [$first, $position + 2];
    }

    private function utf16ToUtf8(string $bytes): string
    {
        if (function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE');
        }

        // ASCII fast path — attribute names are ASCII in every real manifest.
        $out = '';
        for ($i = 0; $i + 1 < strlen($bytes); $i += 2) {
            $code = ord($bytes[$i]) | (ord($bytes[$i + 1]) << 8);
            $out .= $code < 0x80 ? chr($code) : '?';
        }

        return $out;
    }

    /**
     * Read one entry from a ZIP archive. When $name is null, $pattern is a
     * regular expression matched against entry names instead.
     */
    private function readEntry($handle, ?string $name, ?string $pattern = null): ?string
    {
        $size = (int) fstat($handle)['size'];
        $tailLength = min($size, 65557);
        fseek($handle, $size - $tailLength);
        $tail = (string) fread($handle, $tailLength);

        $eocd = strrpos($tail, "PK\x05\x06");

        if ($eocd === false) {
            return null;
        }

        $eocdAbsolute = $size - $tailLength + $eocd;
        $centralDirectoryOffset = unpack('V', substr($tail, $eocd + 16, 4))[1];
        $entryCount = unpack('v', substr($tail, $eocd + 10, 2))[1];

        fseek($handle, $centralDirectoryOffset);
        $directory = (string) fread($handle, max(0, $size - $centralDirectoryOffset));

        $cursor = 0;
        $entries = min($entryCount, 10000);

        for ($i = 0; $i < $entries; $i++) {
            if (substr($directory, $cursor, 4) !== "PK\x01\x02") {
                break;
            }

            $entry = unpack(
                'vversionMade/vversionNeeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed/vnameLength/vextraLength/vcommentLength/vdisk/vinternal/Vexternal/VlocalOffset',
                substr($directory, $cursor + 4, 42)
            );

            $entryName = substr($directory, $cursor + 46, $entry['nameLength']);

            $matches = $name !== null
                ? $entryName === $name
                : ($pattern !== null && preg_match($pattern, $entryName) === 1);

            if ($matches) {
                $data = $this->readLocalEntry($handle, (int) $entry['localOffset'], (int) $entry['compressed'], (int) $entry['method'], (int) $entry['uncompressed']);

                if ($data !== null || $name !== null) {
                    return $data;
                }
            }

            $cursor += 46 + $entry['nameLength'] + $entry['extraLength'] + $entry['commentLength'];
        }

        return null;
    }

    private function readLocalEntry($handle, int $localOffset, int $compressedSize, int $method, int $uncompressedSize): ?string
    {
        if ($compressedSize <= 0 || $compressedSize > self::MAX_MANIFEST_BYTES * 4) {
            return null;
        }

        fseek($handle, $localOffset);
        $header = (string) fread($handle, 30);

        if (strlen($header) < 30 || substr($header, 0, 4) !== "PK\x03\x04") {
            return null;
        }

        $nameLength = unpack('v', substr($header, 26, 2))[1];
        $extraLength = unpack('v', substr($header, 28, 2))[1];

        fseek($handle, $localOffset + 30 + $nameLength + $extraLength);
        $compressed = (string) fread($handle, $compressedSize);

        if ($method === 0) {
            return $compressed;
        }

        if ($method !== 8) {
            return null;
        }

        $inflated = @gzinflate($compressed);

        if ($inflated === false) {
            return null;
        }

        if ($uncompressedSize > 0 && strlen($inflated) > self::MAX_MANIFEST_BYTES) {
            return null;
        }

        return $inflated;
    }

    /** @param  string  $pkcs7  DER-encoded PKCS#7 signature block */
    private function certificateFingerprint(string $pkcs7): ?string
    {
        if (! function_exists('openssl_pkcs7_verify') || ! function_exists('openssl_x509_fingerprint')) {
            return null;
        }

        $temporary = tempnam(sys_get_temp_dir(), 'wcp-apk-cert-');

        if ($temporary === false) {
            return null;
        }

        try {
            file_put_contents($temporary, $pkcs7);

            $output = $temporary.'.pem';
            $certificates = [];
            @openssl_pkcs7_verify($temporary, PKCS7_NOVERIFY | PKCS7_BINARY, $output, [], $certificates);
            @unlink($output);

            $certificate = $certificates[0] ?? null;

            if (! is_string($certificate) || $certificate === '') {
                return null;
            }

            $fingerprint = openssl_x509_fingerprint($certificate, 'sha256');

            return $fingerprint === false ? null : $this->normaliseFingerprint($fingerprint);
        } catch (\Throwable $e) {
            return null;
        } finally {
            @unlink($temporary);
        }
    }

    /** Uppercase hex, no separators: "aa:bb" and "AABB" compare equal. */
    public function normaliseFingerprint(?string $fingerprint): string
    {
        return strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $fingerprint) ?? '');
    }
}
