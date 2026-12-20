<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * A course's text from an attached file on /quiz/new or /quiz/edit (D25), instead
 * of pasting it. Only plain text and Markdown are read: the file's name must end
 * in .md, .markdown or .txt, and its bytes must look like text (no NUL bytes, and
 * finfo says text/*), so a PDF, Word file or image renamed to .txt is refused.
 * The file is never stored: its text goes on exactly like pasted text, through
 * CourseBuilder's checks and cleaning, and reaches the model only inside the
 * lesson boundary (D18).
 */
final class CourseFile
{
    /** Enough for CourseBuilder::MAX_TOTAL_CHARS even in 4-byte characters, plus headings. */
    public const MAX_BYTES = 1_000_000;
    public const EXTENSIONS = ['md', 'markdown', 'txt'];

    /**
     * The text of one entry of $_FILES, or null when no file was attached.
     *
     * @param mixed $file $_FILES['file'] or null
     * @throws \InvalidArgumentException with a message for the visitor
     */
    public static function fromUpload(mixed $file): ?string
    {
        if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
            return null;
        }
        $error = (int) $file['error'];
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new \InvalidArgumentException(self::tooLarge());
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
            throw new \InvalidArgumentException('The file could not be uploaded. Try again.');
        }
        if ((int) ($file['size'] ?? 0) > self::MAX_BYTES || filesize($tmp) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(self::tooLarge());
        }

        return self::decode((string) file_get_contents($tmp), (string) ($file['name'] ?? ''));
    }

    /**
     * The file's bytes as UTF-8 text. UTF-8 (with or without a BOM) and UTF-16 with
     * a BOM are read as such; anything else that isn't valid UTF-8 is read as
     * Windows-1252, the usual encoding of older Windows text files.
     *
     * @throws \InvalidArgumentException with a message for the visitor
     */
    public static function decode(string $bytes, string $name): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new \InvalidArgumentException('Attach a text or Markdown file (.md, .markdown or .txt). For a PDF or Word file, copy its text into the box instead.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(self::tooLarge());
        }

        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            $text = @mb_convert_encoding(substr($bytes, 2), 'UTF-8', str_starts_with($bytes, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
            $bytes = is_string($text) ? $text : '';
        } elseif (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }

        if (trim($bytes) === '') {
            throw new \InvalidArgumentException('The attached file is empty.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (str_contains($bytes, "\0") || !is_string($mime) || !str_starts_with($mime, 'text/')) {
            throw new \InvalidArgumentException('The attached file is not a text file. Attach a .md or .txt file, or copy the text into the box.');
        }

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    private static function tooLarge(): string
    {
        return 'The attached file is too large: at most ' . number_format(self::MAX_BYTES / 1_000_000) . ' MB.';
    }
}
