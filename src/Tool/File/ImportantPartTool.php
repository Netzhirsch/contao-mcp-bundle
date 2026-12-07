<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Tool\File;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\Dbafs;
use Contao\FilesModel;
use Contao\StringUtil;
use Contao\Versions;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use FOS\HttpCacheBundle\CacheManager;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Netzhirsch\ContaoMcpBundle\Service\AuthorResolver;
use Netzhirsch\ContaoMcpBundle\Service\Usage\UsageScanner;
use Netzhirsch\ContaoMcpBundle\Service\Usage\UsageTarget;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

/**
 * `file_set_important_part` — the "important part" of an image
 * (tl_files.importantPartX/Y/Width/Height), which Contao keeps inside every
 * crop it makes from the image.
 *
 * `file_get` and `files_list` have always shown it; nothing could write it.
 * Asked for by VfB Lübeck: 41 player portraits whose square avatars and squad
 * cards should be cut around the face, not out of the middle of the picture.
 *
 * The values are RELATIVE (0–1), as Contao stores them since 4.8. A model
 * looking at a picture thinks in pixels, so a value above 1 is answered with
 * the image's size and how to convert, instead of a bare range error.
 *
 * Nothing in assets/images needs deleting: Contao names a derivative after a
 * hash that includes the crop coordinates, and those follow from the important
 * part — a changed part gives new file names, and the next render makes them.
 * Deleting the old ones would even hurt: a cached page still pointing at them
 * would show broken images. What has to go is that cached page, so the records
 * that use the image are looked up and their cache tags invalidated, the way
 * saving those records in the backend does.
 */
final class ImportantPartTool
{
    /**
     * What Contao crops. SVG is a vector file — there is nothing to cut — and
     * the backend does not show the fields for it either.
     */
    private const CROPPABLE = ['jpg', 'jpeg', 'png', 'webp', 'avif', 'gif'];

    private const MAX_ITEMS = 100;

    /** The tolerance contao/image allows for x + width and y + height. */
    private const ROUNDING = 1 / 100000;

    private const PART_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'x' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
            'y' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
            'width' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
            'height' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
        ],
        'required' => ['x', 'y', 'width', 'height'],
    ];

    /** How many invalidated cache tags the answer lists before it only counts. */
    private const TAGS_LISTED = 50;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly LoggerInterface $logger,
        private readonly PathResolver $paths,
        private readonly AuthorResolver $authorResolver,
        private readonly Connection $connection,
        private readonly UsageScanner $usage,
        // FOSHttpCache directly, as page_cache_invalidate does: Contao's own
        // contao.cache.tag_manager does not exist in Contao 5.3.
        private readonly CacheManager $cacheManager,
        private readonly ContainerBagInterface $parameters,
    ) {
    }

    /**
     * @param list<mixed>|null $items
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'file_set_important_part',
        description: <<<'DESC'
            Sets the "important part" of an image: the area Contao keeps inside every crop it
            makes (avatars, square thumbnails, image sizes with mode crop). Same as "Wichtigen
            Bereich festlegen" in the file manager.

            Values are RELATIVE to the image, 0 to 1 — NOT pixels: {x: 0.3, y: 0.08, width: 0.4,
            height: 0.32} is a box starting 30 % from the left and 8 % from the top, 40 % wide
            and 32 % high. x + width and y + height must not exceed 1. {x: 0, y: 0, width: 0,
            height: 0} removes it (the whole image counts again).

            One image: `path` + `important_part`. Several: `items: [{path, important_part}, …]`,
            up to 100, all or nothing — one invalid entry and nothing changes. Only jpg, jpeg,
            png, webp, avif and gif; SVG is refused. Cached pages that use the image are
            invalidated; the new crops are made on their next render. Logged to tl_log, with a
            version per file.
        DESC,
    )]
    public function set(
        ?string $path = null,
        // Spelled out: a parameter-level `definition` is not honoured (see
        // File\Tool::META_ITEM_SCHEMA), and a typeless property is dropped by
        // fragile clients.
        #[Schema(type: 'object', properties: self::PART_SCHEMA['properties'], required: self::PART_SCHEMA['required'], description: 'Relative box, 0 to 1 — not pixels. All four 0 removes it.')] mixed $important_part = null,
        #[Schema(type: 'array', items: ['type' => 'object', 'properties' => ['path' => ['type' => 'string'], 'important_part' => self::PART_SCHEMA], 'required' => ['path', 'important_part']], maxItems: self::MAX_ITEMS, description: 'Several images at once, instead of path + important_part.')] ?array $items = null,
    ): array {
        $entries = self::entries($path, $important_part, $items);

        if (isset($entries['error'])) {
            return $entries;
        }

        $this->framework->initialize();

        $allowed = $this->croppableExtensions();
        $planned = [];
        $seen = [];

        // Everything is checked before anything is written.
        foreach ($entries as $entry) {
            $relative = $entry['path'];

            try {
                $absolute = $this->paths->resolveAbsolute($relative);
            } catch (\InvalidArgumentException $e) {
                return ['error' => 'invalid_path', 'message' => $e->getMessage(), 'path' => $relative];
            }

            if (!is_file($absolute)) {
                return ['error' => 'not_found', 'message' => "File not found: {$relative}", 'path' => $relative];
            }

            $dbafsPath = $this->paths->toDbafsPath($relative);

            if (isset($seen[$dbafsPath])) {
                return ['error' => 'duplicate_path', 'message' => sprintf('%s is in the list twice. Give each image once.', $relative), 'path' => $relative];
            }
            $seen[$dbafsPath] = true;

            $extension = strtolower(pathinfo($absolute, \PATHINFO_EXTENSION));

            if (!\in_array($extension, $allowed, true)) {
                return [
                    'error' => 'not_croppable',
                    'message' => sprintf('%s is a .%s file. Contao crops %s images only; an important part means nothing for anything else.', $relative, $extension, implode(', ', $allowed)),
                    'path' => $relative,
                ];
            }

            $part = self::normalise($entry['part'], self::pixelSize($absolute));

            if (\is_string($part)) {
                return ['error' => 'invalid_important_part', 'message' => $part, 'path' => $relative];
            }

            $model = FilesModel::findByPath($dbafsPath) ?? Dbafs::addResource($dbafsPath);

            if (!$model instanceof FilesModel) {
                return ['error' => 'dbafs_sync_failed', 'message' => "Could not register the file in tl_files: {$relative}", 'path' => $relative];
            }

            $planned[] = ['relative' => $this->paths->fromDbafsPath($dbafsPath), 'dbafs' => $dbafsPath, 'absolute' => $absolute, 'model' => $model, 'part' => $part];
        }

        $this->connection->transactional(function () use ($planned): void {
            foreach ($planned as $plan) {
                $this->write($plan['model'], $plan['part']);
            }
        });

        $results = [];

        foreach ($planned as $plan) {
            $part = $plan['part'];
            $reset = 0.0 === $part['width'];

            $this->log(
                $reset
                    ? sprintf('Removed the important part of %s via MCP', $plan['dbafs'])
                    : sprintf('Set the important part of %s to x=%s y=%s width=%s height=%s via MCP', $plan['dbafs'], $part['x'], $part['y'], $part['width'], $part['height']),
                __METHOD__,
            );

            $results[] = [
                'path' => $plan['relative'],
                'important_part' => $reset ? null : $part,
                'pixels' => $reset ? null : self::inPixels($part, self::pixelSize($plan['absolute'])),
            ];
        }

        $cache = $this->invalidatePagesUsing(array_map(static fn (array $plan): FilesModel => $plan['model'], $planned));

        return $path !== null
            ? $results[0] + ['updated' => true, 'page_cache' => $cache]
            : ['updated' => \count($results), 'items' => $results, 'page_cache' => $cache];
    }

    /**
     * The value as {x, y, width, height} of floats, or a message saying what
     * is wrong with it. All zero is the reset.
     *
     * @param array{0: int, 1: int}|null $pixels the image's size, for the hint when pixels arrive
     *
     * @return array{x: float, y: float, width: float, height: float}|string
     */
    public static function normalise(mixed $value, ?array $pixels = null): array|string
    {
        if (\is_string($value)) {
            $decoded = json_decode($value, true);
            $value = \is_array($decoded) ? $decoded : $value;
        }

        if (!\is_array($value)) {
            return 'important_part must be an object {x, y, width, height} with values from 0 to 1. To remove it, pass {x: 0, y: 0, width: 0, height: 0}.';
        }

        $part = [];

        foreach (['x', 'y', 'width', 'height'] as $key) {
            $raw = $value[$key] ?? null;

            if (\is_bool($raw) || !is_numeric($raw) || !is_finite((float) $raw)) {
                return sprintf('important_part.%s is missing or not a number. Give x, y, width and height, each from 0 to 1.', $key);
            }

            $part[$key] = (float) $raw;
        }

        $unknown = array_diff(array_keys($value), ['x', 'y', 'width', 'height']);
        if ($unknown !== []) {
            return sprintf('important_part takes x, y, width and height only, not %s.', implode(', ', $unknown));
        }

        if (max($part) > 1) {
            $hint = $pixels !== null
                ? sprintf(' This image is %d × %d px: divide x and width by %d, y and height by %d.', $pixels[0], $pixels[1], $pixels[0], $pixels[1])
                : ' Divide x and width by the image width, y and height by its height.';

            return 'The values are relative to the image (0 to 1), not pixels.'.$hint;
        }

        if (min($part) < 0) {
            return 'x, y, width and height must not be negative.';
        }

        if ($part === ['x' => 0.0, 'y' => 0.0, 'width' => 0.0, 'height' => 0.0]) {
            return $part;
        }

        if (0.0 === $part['width'] || 0.0 === $part['height']) {
            return 'width and height must both be greater than 0 — Contao ignores an important part without area. To remove it, set all four values to 0.';
        }

        foreach ([['x', 'width'], ['y', 'height']] as [$offset, $size]) {
            $end = $part[$offset] + $part[$size];

            if ($end - 1 > self::ROUNDING) {
                return sprintf('%s + %s is %s, but the box has to stay inside the image: %s + %s must not exceed 1.', $offset, $size, rtrim(rtrim(sprintf('%.6F', $end), '0'), '.'), $offset, $size);
            }

            // A rounding error a little past 1 is cut back, as contao/image does.
            if ($end > 1) {
                $part[$size] = 1 - $part[$offset];
            }
        }

        return $part;
    }

    /**
     * @param list<mixed>|null $items
     *
     * @return list<array{path: string, part: mixed}>|array{error: string, message: string}
     */
    private static function entries(?string $path, mixed $part, ?array $items): array
    {
        if (($path === null) === ($items === null)) {
            return ['error' => 'invalid_input', 'message' => 'Pass either `path` with `important_part` (one image) or `items` (several), not both and not neither.'];
        }

        if ($path !== null) {
            if ($part === null) {
                return ['error' => 'important_part_required', 'message' => 'Pass important_part {x, y, width, height} with values from 0 to 1. To remove it, pass {x: 0, y: 0, width: 0, height: 0}.'];
            }

            return [['path' => $path, 'part' => $part]];
        }

        if ($items === [] || \count($items) > self::MAX_ITEMS) {
            return ['error' => 'invalid_input', 'message' => sprintf('`items` takes 1 to %d entries.', self::MAX_ITEMS)];
        }

        $entries = [];

        foreach (array_values($items) as $i => $item) {
            if (!\is_array($item) || !\is_string($item['path'] ?? null) || trim($item['path']) === '') {
                return ['error' => 'invalid_input', 'message' => sprintf('items[%d] needs a path string.', $i)];
            }

            if (!\array_key_exists('important_part', $item)) {
                return ['error' => 'important_part_required', 'message' => sprintf('items[%d] (%s) has no important_part. To remove it, pass {x: 0, y: 0, width: 0, height: 0}.', $i, $item['path'])];
            }

            // An explicit null in a batch entry is a deliberate reset — unlike
            // a missing single parameter, it cannot be a forgotten argument.
            $entries[] = ['path' => $item['path'], 'part' => $item['important_part'] ?? ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 0]];
        }

        return $entries;
    }

    /**
     * @param array{x: float, y: float, width: float, height: float} $part
     */
    private function write(FilesModel $model, array $part): void
    {
        $versions = null;

        // A version is a convenience for undoing; failing to make one must
        // not stop the change the caller asked for.
        try {
            $versions = new Versions('tl_files', (int) $model->id);
            $versions->setUsername($this->authorResolver->getLogUsername());
            $versions->setUserId($this->authorResolver->resolve());
            $versions->initialize();
        } catch (\Throwable $e) {
            $this->logger->warning('Could not prepare a version for tl_files.', ['id' => $model->id, 'exception' => $e]);
            $versions = null;
        }

        $model->importantPartX = $part['x'];
        $model->importantPartY = $part['y'];
        $model->importantPartWidth = $part['width'];
        $model->importantPartHeight = $part['height'];
        $model->tstamp = time();
        $model->save();

        try {
            $versions?->create();
        } catch (\Throwable $e) {
            $this->logger->warning('Could not create a version for tl_files.', ['id' => $model->id, 'exception' => $e]);
        }
    }

    /**
     * Invalidates the cached pages showing these images: every record that
     * points at one of them (an image element, a news teaser, a gallery, …),
     * plus the article and page around an element — the tags Contao puts on
     * a response when it renders those records.
     *
     * A page that shows an image without a record pointing at it — a path
     * written into a template, a module of its own that does not tag its
     * output — is not found this way; the answer says so.
     *
     * @param list<FilesModel> $models
     *
     * @return array<string, mixed>
     */
    private function invalidatePagesUsing(array $models): array
    {
        $uuids = [];

        foreach ($models as $model) {
            if (\is_string($model->uuid) && $model->uuid !== '') {
                $uuids[] = StringUtil::binToUuid($model->uuid);
            }
        }

        $tags = [];

        foreach ($models as $model) {
            $tags['contao.db.tl_files.'.$model->id] = true;
        }

        try {
            $scan = $this->usage->scan(
                new UsageTarget(type: 'file', table: 'tl_files', id: 0, label: 'important part', contents: $uuids),
                [],
                false,
                500,
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Usage scan for page-cache invalidation failed.', ['exception' => $e]);
            $scan = ['references' => [], 'truncated' => false];
        }

        $content = [];
        $articles = [];

        foreach ($scan['references'] as $reference) {
            $table = (string) ($reference['table'] ?? '');
            $id = (int) ($reference['id'] ?? 0);

            // Permission tables (filemounts) are not rendered on any page.
            if (($reference['blocking'] ?? true) === false || preg_match('/^tl_[a-z0-9_]+$/', $table) !== 1 || $id <= 0) {
                continue;
            }

            $tags['contao.db.'.$table.'.'.$id] = true;

            if ($table === 'tl_content') {
                $content[] = $id;
            } elseif ($table === 'tl_article') {
                $articles[] = $id;
            }
        }

        foreach ($this->parentsOf('tl_content', $content) as $parent) {
            $tags['contao.db.'.$parent['ptable'].'.'.$parent['pid']] = true;

            if ($parent['ptable'] === 'tl_article') {
                $articles[] = $parent['pid'];
            }
        }

        foreach ($this->parentsOf('tl_article', $articles) as $parent) {
            $tags['contao.db.tl_page.'.$parent['pid']] = true;
        }

        $list = array_keys($tags);
        $error = null;

        try {
            $this->cacheManager->invalidateTags($list);
            $this->cacheManager->flush();
        } catch (\Throwable $e) {
            $this->logger->warning('Page-cache invalidation after an important-part change failed.', ['exception' => $e]);
            $error = $e->getMessage();
        }

        return [
            'invalidated_tags' => \count($list),
            'tags' => \array_slice($list, 0, self::TAGS_LISTED),
            'records_using_the_images' => \count($scan['references']),
            'error' => $error,
            'note' => 'A page that shows the image without a record pointing at it (path in a template, a module that does not tag its output) keeps its cached copy — page_cache_invalidate refreshes it.',
        ];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<array{ptable: string, pid: int}>
     */
    private function parentsOf(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $column = $table === 'tl_content' ? 'ptable' : "'tl_page'";

        try {
            $rows = $this->connection->fetchAllAssociative(
                sprintf('SELECT %s AS ptable, pid FROM %s WHERE id IN (?)', $column, $table),
                [$ids],
                [ArrayParameterType::INTEGER],
            );
        } catch (\Throwable) {
            return [];
        }

        $parents = [];

        foreach ($rows as $row) {
            $ptable = (string) ($row['ptable'] ?? '');
            $pid = (int) ($row['pid'] ?? 0);

            if (preg_match('/^tl_[a-z0-9_]+$/', $ptable) === 1 && $pid > 0) {
                $parents[] = ['ptable' => $ptable, 'pid' => $pid];
            }
        }

        return $parents;
    }

    /**
     * The briefed list, narrowed to what this installation can actually
     * process (contao.image.valid_extensions — avif and webp depend on the
     * image library).
     *
     * @return list<string>
     */
    private function croppableExtensions(): array
    {
        if (!$this->parameters->has('contao.image.valid_extensions')) {
            return self::CROPPABLE;
        }

        $valid = array_map('strtolower', (array) $this->parameters->get('contao.image.valid_extensions'));

        return array_values(array_intersect(self::CROPPABLE, $valid));
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private static function pixelSize(string $absolute): ?array
    {
        $size = @getimagesize($absolute);

        return \is_array($size) && $size[0] > 0 && $size[1] > 0 ? [(int) $size[0], (int) $size[1]] : null;
    }

    /**
     * The box in pixels, so the caller can check it against the picture.
     *
     * @param array{x: float, y: float, width: float, height: float} $part
     * @param array{0: int, 1: int}|null                            $pixels
     *
     * @return array{x: int, y: int, width: int, height: int, image_width: int, image_height: int}|null
     */
    private static function inPixels(array $part, ?array $pixels): ?array
    {
        if ($pixels === null) {
            return null;
        }

        return [
            'x' => (int) round($part['x'] * $pixels[0]),
            'y' => (int) round($part['y'] * $pixels[1]),
            'width' => (int) round($part['width'] * $pixels[0]),
            'height' => (int) round($part['height'] * $pixels[1]),
            'image_width' => $pixels[0],
            'image_height' => $pixels[1],
        ];
    }

    private function log(string $message, string $caller): void
    {
        $this->logger->info($message, ['contao' => new ContaoContext($caller, ContaoContext::FILES, $this->authorResolver->getLogUsername(), null, null, $this->authorResolver->getLogSource())]);
    }
}
