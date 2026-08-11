<?php
declare(strict_types=1);

namespace TinyAgent;

use RuntimeException;

final class AttachmentStore
{
    private const EXTENSIONS = ['html', 'htm', 'md', 'markdown', 'json', 'csv', 'txt'];

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? AGENT_ROOT . '/storage/uploads';
        if (!is_dir($this->directory) && !mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Upload storage is unavailable.');
        }
    }

    /** @param array<string,mixed>|null $upload @return array<string,mixed>|null */
    public function storeUploaded(?array $upload): ?array
    {
        if ($upload === null || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Document upload failed with code ' . $error . '.');
        }
        $temporary = (string) ($upload['tmp_name'] ?? '');
        $original = basename(str_replace('\\', '/', (string) ($upload['name'] ?? 'document')));
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new RuntimeException('Unsupported document type. Use HTML, Markdown, JSON, CSV, or TXT.');
        }
        $size = (int) ($upload['size'] ?? 0);
        $max = Config::int('MAX_UPLOAD_BYTES', 262144);
        if ($size < 1 || $size > $max) {
            throw new RuntimeException('Document must be between 1 byte and ' . $max . ' bytes.');
        }
        $content = file_get_contents($temporary);
        if (!is_string($content) || strlen($content) !== $size || str_contains($content, "\0") || preg_match('//u', $content) !== 1) {
            throw new RuntimeException('The uploaded document must contain UTF-8 text.');
        }

        $id = bin2hex(random_bytes(16));
        $storedName = $id . '.' . $extension;
        $destination = $this->directory . '/' . $storedName;
        if (!move_uploaded_file($temporary, $destination)) {
            throw new RuntimeException('Could not store the uploaded document.');
        }
        @chmod($destination, 0660);
        return [
            'id' => $id,
            'name' => substr($original, 0, 180),
            'extension' => $extension,
            'size' => $size,
            'sha256' => hash('sha256', $content),
            'stored_name' => $storedName,
        ];
    }

    /** @param array<string,mixed> $attachment */
    public function read(array $attachment): string
    {
        $path = $this->path($attachment);
        $content = file_get_contents($path);
        if (!is_string($content) || !hash_equals((string) ($attachment['sha256'] ?? ''), hash('sha256', $content))) {
            throw new RuntimeException('Uploaded document checksum mismatch.');
        }
        return $content;
    }

    /** @param array<string,mixed> $attachment */
    public function assertCompatible(array $attachment, string $targetPath): void
    {
        $source = strtolower((string) ($attachment['extension'] ?? ''));
        $target = strtolower(pathinfo($targetPath, PATHINFO_EXTENSION));
        $families = [['html', 'htm'], ['md', 'markdown'], ['json'], ['csv'], ['txt']];
        foreach ($families as $family) {
            if (in_array($source, $family, true) && in_array($target, $family, true)) { return; }
        }
        throw new RuntimeException('A verbatim replacement requires the uploaded document and target file to have matching types.');
    }

    /** @param array<string,mixed> $attachment */
    public function remove(array $attachment): void
    {
        $path = $this->path($attachment);
        if (is_file($path)) { @unlink($path); }
    }

    /** @param array<string,mixed> $attachment */
    private function path(array $attachment): string
    {
        $id = (string) ($attachment['id'] ?? '');
        $extension = strtolower((string) ($attachment['extension'] ?? ''));
        $stored = (string) ($attachment['stored_name'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id) || !in_array($extension, self::EXTENSIONS, true) || $stored !== $id . '.' . $extension) {
            throw new RuntimeException('Uploaded document metadata is invalid.');
        }
        $path = $this->directory . '/' . $stored;
        if (!is_file($path) || is_link($path)) { throw new RuntimeException('Uploaded document was not found.'); }
        return $path;
    }
}
