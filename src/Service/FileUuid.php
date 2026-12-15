<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Service;

use Contao\FilesModel;
use Contao\StringUtil;
use Contao\System;
use Contao\Validator;

/**
 * Turns what a caller can reasonably send for a `fileTree` field into the
 * 16-byte binary UUID the column actually holds.
 *
 * Contao stores file references as `binary(16)`. The backend picker writes that
 * shape; a programmatic Model write does not, because DCA save_callbacks only
 * run for form submissions. So a raw 36-character UUID string or a `files/…`
 * path goes straight into a 16-byte column and MySQL answers
 * "SQLSTATE[22001]: Data too long" — the write fails hard rather than
 * truncating, which is the better of the two, but unusable either way.
 *
 * Accepted, matching what the backend picker itself produces:
 *   - string UUID, with or without dashes
 *   - a path below the upload directory, with or without it in front
 *     (`files/layout/logo.png` or `layout/logo.png`)
 *   - an already-binary UUID (idempotent, so re-writing a read value works)
 *   - empty string or null → null, i.e. "no file"
 */
final class FileUuid
{
    /**
     * "single" | "multiple" when a DCA field definition is a fileTree that
     * stores binary UUIDs, null for anything else.
     *
     * The column type counts as well as the widget: an extension that declares
     * a fileTree but keeps the path as text must get the text, not 16 bytes it
     * cannot read.
     */
    public static function kindOf(mixed $definition): ?string
    {
        if (!\is_array($definition) || ($definition['inputType'] ?? null) !== 'fileTree') {
            return null;
        }

        $sql = $definition['sql'] ?? null;
        $sqlType = strtolower(\is_array($sql) ? (string) ($sql['type'] ?? '') : (string) $sql);
        if (!str_contains($sqlType, 'binary') && !str_contains($sqlType, 'blob')) {
            return null;
        }

        $eval = \is_array($definition['eval'] ?? null) ? $definition['eval'] : [];

        return !empty($eval['multiple']) ? 'multiple' : 'single';
    }

    /**
     * @throws \InvalidArgumentException when the value is neither a UUID nor a known path
     */
    public static function toBinary(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (!\is_string($value)) {
            throw new \InvalidArgumentException(sprintf(
                '"%s" expects a file UUID or a path below the upload directory, got %s.',
                $field,
                get_debug_type($value),
            ));
        }

        // Already binary — a value read back from the database, handed straight
        // back in. Checked first: a 16-byte blob can otherwise look like junk.
        if (Validator::isBinaryUuid($value)) {
            return $value;
        }

        // Contao's Validator::isStringUuid() knows only the dashed lowercase
        // form. The read side of several tools hands out 32 hex characters
        // without dashes — reading a field and writing it back must work.
        if (preg_match('/^[0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}$/i', $value) === 1) {
            return StringUtil::uuidToBin(strtolower($value));
        }

        // A path, the form a human (and an LLM reading files_list) actually has.
        $file = self::findByPath($value);
        if ($file !== null && $file->uuid !== null) {
            return (string) $file->uuid;
        }

        throw new \InvalidArgumentException(sprintf(
            '"%s": "%s" is neither a file UUID nor a path known to tl_files. Use files_list / files_search to find the file, then pass its uuid or its path.',
            $field,
            $value,
        ));
    }

    /**
     * Both spellings of a path: with the upload directory in front, as
     * tl_files stores it (`files/media/a.jpg`), and without it, as the file
     * tools return it in `path` (`media/a.jpg`). Taking the one form the
     * tools hand out and refusing it here would be a trap.
     */
    private static function findByPath(string $path): ?FilesModel
    {
        $path = ltrim($path, '/');

        if (($file = FilesModel::findByPath($path)) !== null) {
            return $file;
        }

        try {
            $uploadPath = trim((string) System::getContainer()->getParameter('contao.upload_path'), '/');
        } catch (\Throwable) {
            $uploadPath = 'files';
        }

        if ($uploadPath === '' || str_starts_with($path, $uploadPath.'/')) {
            return null;
        }

        return FilesModel::findByPath($uploadPath.'/'.$path);
    }

    /**
     * The serialised `list<binary>` a multiple fileTree column holds.
     *
     * @throws \InvalidArgumentException
     */
    public static function toBinaryList(mixed $value, string $field): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }

        if (!\is_array($value)) {
            $value = [$value];
        }

        $binary = [];
        foreach ($value as $entry) {
            $one = self::toBinary($entry, $field);
            if ($one !== null) {
                $binary[] = $one;
            }
        }

        return $binary === [] ? '' : serialize($binary);
    }

    /**
     * The binary UUIDs a fileTree column holds: one, a serialised list, or
     * nothing. For comparing what a write adds against what was there.
     *
     * @return list<string>
     */
    public static function uuidsIn(mixed $column): array
    {
        if (!\is_string($column) || $column === '') {
            return [];
        }

        if (($one = self::binaryOf($column)) !== null) {
            return [$one];
        }

        $list = @unserialize($column, ['allowed_classes' => false]);
        if (!\is_array($list)) {
            return [];
        }

        $uuids = [];
        foreach ($list as $entry) {
            if (($one = self::binaryOf($entry)) !== null) {
                $uuids[] = $one;
            }
        }

        return $uuids;
    }

    /**
     * A UUID in any of the forms the tools see (binary, 32 hex, dashed) as
     * binary, or null when the value is none of them. No path lookup.
     */
    public static function binaryOf(mixed $value): ?string
    {
        if (!\is_string($value) || $value === '') {
            return null;
        }

        if (Validator::isBinaryUuid($value)) {
            return $value;
        }

        if (preg_match('/^[0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}$/i', $value) === 1) {
            return StringUtil::uuidToBin(strtolower($value));
        }

        return null;
    }
}
