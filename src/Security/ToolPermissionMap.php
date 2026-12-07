<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Security;

/**
 * Maps an MCP tool call (name + arguments) to the backend permission it
 * implies, so {@see McpPermissionEnforcer} can ask the right voter.
 *
 * A requirement is one of:
 *   ['kind' => 'none']                                   — read-only meta, no check
 *   ['kind' => 'dc', 'table' => 'tl_x', 'op' => '…',     — Contao DataContainer voter
 *    'id' => ?int, 'fields' => array<string,mixed>|null]
 *   ['kind' => 'module', 'module' => 'files']            — backend module access
 *   ['kind' => 'admin']                                  — admin only
 *   ['kind' => 'proxy']                                  — contao_call, re-check target
 *
 * Design: most tools follow `<entity>_<verb>` and map by convention
 * (entity → table, verb → CRUD op). Everything that doesn't fit is listed
 * explicitly. Unknown tools resolve to {@see requirement()} = null, which the
 * enforcer treats as admin-only (secure default — an unmapped write never
 * silently slips through for a restricted user).
 *
 * Third-party extension tools can opt INTO non-admin parity by declaring their
 * requirement via {@see \Netzhirsch\ContaoMcpBundle\Extension\McpToolPermissionProviderInterface};
 * those declarations are consulted AFTER the core convention, so a core tool
 * can never be overridden by an extension (see {@see ExtensionPermissionMap}).
 */
final class ToolPermissionMap
{
    /** Entity-prefix → Contao table. Longest prefix wins (checked in order). */
    private const ENTITY_TABLES = [
        'news_archive' => 'tl_news_archive',
        'news' => 'tl_news',
        'calendar_event' => 'tl_calendar_events',
        'calendar' => 'tl_calendar',
        'faq_category' => 'tl_faq_category',
        'faq' => 'tl_faq',
        'article' => 'tl_article',
        'content' => 'tl_content',
        'module' => 'tl_module',
        'layout' => 'tl_layout',
        'theme' => 'tl_theme',
        'image_size_item' => 'tl_image_size_item',
        'image_size' => 'tl_image_size',
        'member_group' => 'tl_member_group',
        'member' => 'tl_member',
        'form_field' => 'tl_form_field',
        'form' => 'tl_form',
        'newsletter_channel' => 'tl_newsletter_channel',
        'newsletter_recipient' => 'tl_newsletter_recipients',
        'newsletter' => 'tl_newsletter',
        'comment' => 'tl_comments',
        'url_rewrite' => 'tl_url_rewrite',
        'page' => 'tl_page',
    ];

    /**
     * Explicit per-tool requirements that don't follow the entity_verb
     * convention. Value is a requirement WITHOUT the runtime id/fields (those
     * are filled from args).
     *
     * @var array<string, array<string, mixed>>
     */
    private const SPECIAL = [
        // Discovery / meta — read-only, harmless.
        'contao_search_tools' => ['kind' => 'none'],
        'contao_describe_tool' => ['kind' => 'none'],
        'contao_call' => ['kind' => 'proxy'],
        'ping' => ['kind' => 'none'],
        // Ends in no write verb, so the suffix heuristic would read it as a
        // lookup. It rebuilds a process-wide cache — gate it like changing the
        // rules themselves, since it is the second half of that same act. Not
        // admin-only: that would strand the non-admin who just created a rule.
        'url_rewrite_cache_rebuild' => ['kind' => 'dc', 'table' => 'tl_url_rewrite', 'op' => 'update'],

        'entity_query_options' => ['kind' => 'none'],
        'insert_tags_list' => ['kind' => 'none'],
        // Kept readable for any token ON PURPOSE: this bundle's own error
        // messages tell the caller to run them ("Check with installed_bundles"
        // when a field needs an extension), and a non-admin who cannot ask
        // what is installed cannot act on that advice. They answer what the
        // composer.lock says, nothing about the host.
        'installed_bundles' => ['kind' => 'none'],
        'contao_version' => ['kind' => 'none'],

        // Admin-only.
        //
        // These three answer questions about the HOST, not about the content:
        // absolute paths, the file mode of the OAuth private key, the OS user,
        // PHP extensions, the sanitised config including auth_mode and
        // backend_url, and tl_settings.adminEmail. None of it is needed to edit
        // a page, and all of it is useful to someone deciding what to try next.
        // They were readable by every authenticated caller (audit F08).
        'system_settings' => ['kind' => 'admin'],
        'system_health_check' => ['kind' => 'admin'],
        'server_info' => ['kind' => 'admin'],
        'system_settings_update' => ['kind' => 'admin'],
        'maintenance_run' => ['kind' => 'admin'],
        'maintenance_jobs_list' => ['kind' => 'admin'],
        'page_cache_invalidate' => ['kind' => 'admin'],
        'dbafs_sync' => ['kind' => 'admin'],
        // Touches the cache of the whole installation, not one record — same
        // bar as the other maintenance tools.
        'dca_cache_clear' => ['kind' => 'admin'],

        // Template editor module (file-based, not a DC table).
        'templates_list' => ['kind' => 'module', 'module' => 'tpl_editor'],
        'template_overrides_list' => ['kind' => 'module', 'module' => 'tpl_editor'],
        'template_get' => ['kind' => 'module', 'module' => 'tpl_editor'],
        'template_lookup' => ['kind' => 'module', 'module' => 'tpl_editor'],
        'template_dependencies' => ['kind' => 'module', 'module' => 'tpl_editor'],
        'template_create' => ['kind' => 'module', 'module' => 'tpl_editor'],
        'template_update' => ['kind' => 'module', 'module' => 'tpl_editor'],
        'template_delete' => ['kind' => 'module', 'module' => 'tpl_editor'],
        'template_rename' => ['kind' => 'module', 'module' => 'tpl_editor'],

        // File manager. `module: files` alone was the whole check, which left
        // out the two gates the backend actually applies to a restricted user:
        // WHERE they may work (filemounts) and WHAT they may do (fop f1-f6).
        // tl_files is not a DataContainer table, so no record voter fills that
        // in. `kind: file` carries the operation; hydrate() collects the paths
        // the call touches from its arguments.
        'files_list' => ['kind' => 'file', 'op' => 'read'],
        'files_search' => ['kind' => 'file', 'op' => 'read'],
        'file_get' => ['kind' => 'file', 'op' => 'read'],
        'file_upload' => ['kind' => 'file', 'op' => 'upload'],

        // The chunked upload is one upload split across calls, so every leg of
        // it needs the same right the one-shot tool needs — including the abort,
        // which throws bytes away. Gating only the finish would let anyone
        // without upload rights park data in var/ and make the owner's transfer
        // fail on a size or sequence they did not cause.
        'file_upload_begin' => ['kind' => 'file', 'op' => 'upload'],
        'file_upload_chunk' => ['kind' => 'file', 'op' => 'upload'],
        'file_upload_finish' => ['kind' => 'file', 'op' => 'upload'],
        'file_upload_abort' => ['kind' => 'file', 'op' => 'upload'],
        'file_delete' => ['kind' => 'file', 'op' => 'delete'],
        'file_rename' => ['kind' => 'file', 'op' => 'rename'],
        'file_move' => ['kind' => 'file', 'op' => 'move'],
        'file_update_meta' => ['kind' => 'file', 'op' => 'edit'],
        // Same right as the metadata: it is a field of the file's record.
        'file_set_important_part' => ['kind' => 'file', 'op' => 'edit'],
        // Reading the bytes, as file_get(include_content) does — only the way
        // they travel differs.
        'file_download_begin' => ['kind' => 'file', 'op' => 'read'],
        'folder_create' => ['kind' => 'file', 'op' => 'upload'],
        'folder_delete' => ['kind' => 'file', 'op' => 'delete_recursive'],
        // Publishing a folder changes what the web server serves. Contao has no
        // fop right for it, and it was already admin-only by falling off the
        // map — now it says so on purpose (audit F24).
        'folder_set_public' => ['kind' => 'admin'],

        // Backend users / groups — reference reads, gated by the user module.
        'users_list' => ['kind' => 'module', 'module' => 'user'],
        'user_groups_list' => ['kind' => 'module', 'module' => 'user'],

        // Leads (terminal42/contao-leads) — read-only form submissions, gated
        // by the "lead" backend module (BE_MOD['leads']['lead']). A user who
        // can open that module in the backend sees every lead, so a flat
        // module gate matches backend parity (no per-row ACL on tl_lead).
        'leads_list' => ['kind' => 'module', 'module' => 'lead'],
        'lead_get' => ['kind' => 'module', 'module' => 'lead'],

        // DeepL (numero2/contao-deepl). None of these names contains a write
        // verb, so the suffix heuristic below would read every one of them as a
        // lookup — including the two that overwrite records.
        //
        // deepl_status and deepl_translate touch no Contao record: text in,
        // translation out. That mirrors the host extension, whose button sits
        // in every edit mask a user can already open.
        'deepl_status' => ['kind' => 'none'],
        'deepl_translate' => ['kind' => 'none'],
        // Table comes from the call, so the gate is resolved per call. The tool
        // additionally checks EVERY record it touches (read for a preview,
        // update for a save) — a page tree writes tl_article and tl_content
        // too, and a gate on the argument table alone would not cover those.
        'deepl_translate_records' => ['kind' => 'dc_arg', 'op' => 'update'],
        'deepl_translate_page_tree' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'update'],

        // OpenGraph (numero2/contao-opengraph3). The table is an argument, and
        // the fields sit on records the caller must already be allowed to edit
        // — an og:title is part of the page it belongs to, not a separate
        // permission. opengraph_types answers from the DCA alone: no record is
        // read, so there is nothing to gate beyond having the tool at all.
        'opengraph_get' => ['kind' => 'dc_arg', 'op' => 'read'],
        'opengraph_set' => ['kind' => 'dc_arg', 'op' => 'update'],
        'opengraph_types' => ['kind' => 'none'],

        // Read-only introspection of the site-wide output filter. No record is
        // touched and the answer is the same for every caller, so there is no
        // table to gate on.
        'html_filter_info' => ['kind' => 'none'],
        'html_filter_preview' => ['kind' => 'none'],

        // External-id + move + language-link operate on a table given in args.
        'external_id_set' => ['kind' => 'dc_arg', 'op' => 'update'],
        'external_id_unset' => ['kind' => 'dc_arg', 'op' => 'update'],
        'external_id_lookup' => ['kind' => 'none'],
        'external_ids_list' => ['kind' => 'none'],
        'entity_move' => ['kind' => 'dc_arg', 'op' => 'update'],
        // Was missing, so it fell to the enforcer's secure default — the error
        // said as much ("is not permission-mapped"). Its three siblings above
        // and below are all mapped; this one was an oversight, not a decision,
        // and admin-only locked out exactly the editors who copy things. The
        // tool additionally checks read-on-source and create-under-target with
        // the concrete parent, as the *_create tools do.
        'entity_duplicate' => ['kind' => 'dc_arg', 'op' => 'create'],
        // "_patch" is not one of the write verbs the name heuristic knows, and
        // this one replaces text inside a record — it must never be read as a
        // lookup.
        'entity_field_patch' => ['kind' => 'dc_arg', 'op' => 'update'],
        'entity_language_link' => ['kind' => 'dc_arg', 'op' => 'update'],

        // Page-tree helpers (tl_page reads/writes).
        'pages_list' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'read'],
        'pages_tree' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'read'],
        // Ends in "_tree" but WRITES — the suffix heuristic below would
        // have read it as a lookup and let a read-only user build a page tree.
        'pages_create_tree' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'create'],
        'pages_delete_tree' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'delete'],
        // Same shape for content elements — explicit for the same reason.
        'content_create_tree' => ['kind' => 'dc', 'table' => 'tl_content', 'op' => 'create'],
        'page_translations_tree' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'read'],
        'page_url' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'read'],
        'page_preview' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'read'],
        'language_link_pages' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'update'],

        // Search index: it holds the rendered text of pages, so reading it is
        // a page read. (Protected entries are filtered out in the tool itself —
        // their access depends on frontend member groups, not backend rights.)
        'search_query' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'read'],
        'search_index_status' => ['kind' => 'dc', 'table' => 'tl_page', 'op' => 'read'],

        // Reference lookup. It reads across every table to answer "what breaks
        // if I delete this", so it cannot be expressed as one DataContainer
        // permission — and a restricted user seeing that "some tl_module row
        // links here" would still be a disclosure. Admin-only, matching the
        // MCP backend modules.
        'usage_find' => ['kind' => 'admin'],
    ];

    /**
     * Plural list tools whose name does NOT match a singular ENTITY_TABLES
     * prefix (e.g. "articles_list" vs prefix "article", "member_groups_list"
     * vs "member_group_") — they would otherwise fall through to admin-only or
     * resolve to the wrong parent table. All are read-only listings.
     *
     * @var array<string, string>
     */
    private const LIST_TABLES = [
        'news_list' => 'tl_news',
        'news_archives_list' => 'tl_news_archive',
        'articles_list' => 'tl_article',
        'calendars_list' => 'tl_calendar',
        'calendar_events_list' => 'tl_calendar_events',
        'faqs_list' => 'tl_faq',
        'faq_categories_list' => 'tl_faq_category',
        'themes_list' => 'tl_theme',
        'layouts_list' => 'tl_layout',
        'modules_list' => 'tl_module',
        'image_sizes_list' => 'tl_image_size',
        'image_size_items_list' => 'tl_image_size_item',
        'members_list' => 'tl_member',
        'member_groups_list' => 'tl_member_group',
        'forms_list' => 'tl_form',
        'form_fields_list' => 'tl_form_field',
        'newsletters_list' => 'tl_newsletter',
        'newsletter_channels_list' => 'tl_newsletter_channel',
        'newsletter_recipients_list' => 'tl_newsletter_recipients',
        'comments_list' => 'tl_comments',
        'url_rewrites_list' => 'tl_url_rewrite',
    ];

    /** Control args that are never real entity fields (excluded from field-level alexf checks). */
    private const CONTROL_ARGS = ['confirm_destructive', 'cascade', 'id', 'limit', 'offset', 'q', 'filters'];

    /**
     * Arguments named for the caller, not for the column they write.
     *
     * The voters read columns. NewsAccessVoter looks for the archive in `pid`.
     * Handed `archive_id`, it found no parent, asked about archive 0 and said
     * no. That happened to every restricted editor on every news_create,
     * whatever their rights (reported from a live site). An update that moved
     * a record was the other way round and worse: the voter saw no new parent,
     * checked only the old one, and the record went into a container the
     * editor may not touch.
     *
     * Everything else here is the field rights' half of the same mistake. The
     * field check skips a name the DCA does not know, so `author_id`,
     * `home_dir` or `css_class` were written without the field right on
     * `author`, `homeDir` or `cssClass`. The renames are the FieldMappers'
     * (and, for the tools without one, the tool's own) — keep them in step.
     * A key in a `fields` or `extras` object is translated the same way.
     *
     * @var array<string, array<string, string>>
     */
    private const ARG_COLUMNS = [
        'tl_news' => ['archive_id' => 'pid', 'author_id' => 'author'],
        'tl_calendar_events' => ['calendar_id' => 'pid', 'author_id' => 'author'],
        'tl_faq' => ['category_id' => 'pid', 'author_id' => 'author'],
        'tl_article' => ['page_id' => 'pid', 'author_id' => 'author'],
        'tl_newsletter' => [
            'channel_id' => 'pid', 'mailer_transport' => 'mailerTransport', 'sender_name' => 'senderName',
            'send_text' => 'sendText', 'external_images' => 'externalImages', 'add_file' => 'addFile',
        ],
        'tl_newsletter_recipients' => ['channel_id' => 'pid'],
        'tl_newsletter_channel' => ['jump_to' => 'jumpTo', 'mailer_transport' => 'mailerTransport', 'sender_name' => 'senderName'],
        'tl_form' => [
            'jump_to' => 'jumpTo', 'mailer_transport' => 'mailerTransport', 'target_table' => 'targetTable',
            'custom_tpl' => 'customTpl', 'form_id' => 'formID', 'allow_tags' => 'allowTags',
            'send_via_email' => 'sendViaEmail', 'skip_empty' => 'skipEmpty', 'store_values' => 'storeValues',
        ],
        'tl_form_field' => ['form_id' => 'pid'],
        'tl_image_size' => [
            'theme_id' => 'pid', 'resize_mode' => 'resizeMode', 'css_class' => 'cssClass',
            'preserve_metadata' => 'preserveMetadata', 'preserve_metadata_fields' => 'preserveMetadataFields',
            'skip_if_dimensions_match' => 'skipIfDimensionsMatch', 'lazy_loading' => 'lazyLoading',
        ],
        'tl_image_size_item' => ['image_size_id' => 'pid', 'resize_mode' => 'resizeMode'],
        'tl_layout' => [
            'theme_id' => 'pid', 'header_height' => 'headerHeight', 'footer_height' => 'footerHeight',
            'width_left' => 'widthLeft', 'width_right' => 'widthRight', 'lightbox_size' => 'lightboxSize',
            'default_image_densities' => 'defaultImageDensities', 'title_tag' => 'titleTag', 'css_class' => 'cssClass',
            'combine_scripts' => 'combineScripts', 'minify_markup' => 'minifyMarkup', 'add_jquery' => 'addJQuery',
            'add_mootools' => 'addMooTools', 'external_js' => 'externalJs',
        ],
        'tl_module' => ['theme_id' => 'pid'],
        'tl_member' => ['date_of_birth' => 'dateOfBirth', 'assign_dir' => 'assignDir', 'home_dir' => 'homeDir'],
        'tl_member_group' => ['jump_to' => 'jumpTo'],
        'tl_comments' => ['reply_author' => 'author', 'add_reply' => 'addReply', 'notified_reply' => 'notifiedReply'],
    ];

    /**
     * Arguments that say the opposite of the column they write: `active`
     * lands in `disable`, `invisible` or `inactive`. Renaming alone is not
     * enough. `active: false` against a stored `disable = ''` would compare
     * as unchanged, and an unchanged field needs no right, so the switch
     * that disables an account would pass unchecked. The value is negated as
     * the tools negate it, `(bool)` first: a null `active` disables too.
     *
     * @var array<string, array<string, string>>
     */
    private const NEGATED_ARGS = [
        'tl_member' => ['active' => 'disable'],
        'tl_member_group' => ['active' => 'disable'],
        'tl_image_size_item' => ['active' => 'invisible'],
        'tl_url_rewrite' => ['active' => 'inactive'],
    ];

    /** Arguments that carry more fields as an object; their keys count as written fields. */
    private const NESTED_FIELD_ARGS = ['fields', 'extras'];

    /**
     * What the file manager's rights mean for the installation: an upload adds
     * something, a rename, move or new metadata changes it.
     *
     * @var array<string, string>
     */
    private const FILE_OPERATIONS = [
        'read' => 'read',
        'upload' => 'create',
        'edit' => 'update',
        'rename' => 'update',
        'move' => 'update',
        'delete' => 'delete',
        'delete_recursive' => 'delete',
    ];

    /**
     * Tools that change the installation without a write verb in their name and
     * without an `op` in {@see SPECIAL}. The name heuristic would read every one
     * of them as a lookup, and a read-only switch must not take that guess.
     *
     * @var array<string, string>
     */
    private const OPERATIONS = [
        // Not in SPECIAL at all — admin-only by the enforcer's default — but
        // it rewrites the compiled template cache, so it is no lookup either.
        'template_cache_rebuild' => 'update',
        'template_rename' => 'update',
        'maintenance_run' => 'update',
        'page_cache_invalidate' => 'update',
        'dbafs_sync' => 'update',
        'dca_cache_clear' => 'update',
        'folder_set_public' => 'update',
    ];

    /**
     * Defaulted so the unit tests (and any container without extension tools)
     * can `new ToolPermissionMap()` unchanged; the real container injects the
     * tagged-iterator-backed instance via autowiring.
     */
    public function __construct(
        private readonly ExtensionPermissionMap $extensionMap = new ExtensionPermissionMap(),
    ) {
    }

    /**
     * Resolve the permission requirement for a tool call.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>|null null = unknown tool (caller denies for non-admins)
     */
    public function requirement(string $tool, array $args): ?array
    {
        if (isset(self::SPECIAL[$tool])) {
            return $this->hydrate(self::SPECIAL[$tool], $args);
        }

        // Plural list tools that don't match a singular entity prefix.
        if (isset(self::LIST_TABLES[$tool])) {
            return $this->hydrate(['kind' => 'dc', 'table' => self::LIST_TABLES[$tool], 'op' => 'read'], $args);
        }

        // Convention: <entity>_<verb>.
        foreach (self::ENTITY_TABLES as $prefix => $table) {
            if ($tool === $prefix || str_starts_with($tool, $prefix.'_')) {
                $req = ['kind' => 'dc', 'table' => $table, 'op' => $this->inferOperation($tool)];

                return $this->hydrate($req, $args);
            }
        }

        // Third-party extension tool that declared its own requirement. Checked
        // LAST so a core tool always wins; undeclared extension tools stay null
        // → admin-only (the enforcer's secure default).
        $extReq = $this->extensionMap->baseRequirement($tool);
        if ($extReq !== null) {
            return $this->hydrate($extReq, $args);
        }

        return null;
    }

    /**
     * What a tool does to the installation, whatever its arguments: `read`,
     * `create`, `update` or `delete`. The operator switches (read-only, no
     * deletions) act on this. Null for a tool nothing here knows.
     */
    public function operationOf(string $tool): ?string
    {
        if (isset(self::LIST_TABLES[$tool])) {
            return 'read';
        }

        $base = self::SPECIAL[$tool] ?? null;

        if ($base === null) {
            foreach (self::ENTITY_TABLES as $prefix => $table) {
                if ($tool === $prefix || str_starts_with($tool, $prefix.'_')) {
                    return $this->inferOperation($tool);
                }
            }

            $base = $this->extensionMap->baseRequirement($tool);
        }

        if ($base === null) {
            return self::OPERATIONS[$tool] ?? null;
        }

        $op = $base['op'] ?? null;
        if (\is_string($op)) {
            return ($base['kind'] ?? null) === 'file' ? (self::FILE_OPERATIONS[$op] ?? 'update') : $op;
        }

        return self::OPERATIONS[$tool] ?? $this->inferOperation($tool);
    }

    /**
     * The table a tool works on when its name says so, without looking at the
     * arguments. Null for tools that name the table in a call (`entity_*`) or
     * have none.
     */
    public function tableOf(string $tool): ?string
    {
        $req = $this->requirement($tool, []);

        return ($req['kind'] ?? null) === 'dc' && \is_string($req['table'] ?? null) ? $req['table'] : null;
    }

    /**
     * Fill runtime id/fields from the call arguments.
     *
     * @param array<string, mixed> $req
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function hydrate(array $req, array $args): array
    {
        $kind = $req['kind'] ?? 'none';

        // Resolve a table given in args (external_id_*, entity_move, …).
        if ($kind === 'dc_arg') {
            $table = \is_string($args['table'] ?? null) ? $args['table'] : null;
            // SECURITY: this value is caller-supplied and reaches a SQL
            // identifier position in McpPermissionGuard::loadRecord(), which the
            // controller runs BEFORE the dispatcher's schema validation and
            // before the tool's own allowlist. A prefix check alone would let
            // `tl_user WHERE …-- ` through, so require a strict identifier.
            if ($table === null || preg_match('/^tl_[a-z0-9_]+$/', $table) !== 1) {
                return ['kind' => 'admin']; // can't resolve table → admin-only
            }
            $req = ['kind' => 'dc', 'table' => $table, 'op' => $req['op'] ?? 'update'];
        }

        // Collect every path a file call touches. Both ends of a move or rename
        // matter: landing a file where you may not write is the same problem as
        // taking one from where you may not read.
        if ($kind === 'file') {
            $paths = [];

            foreach (['path', 'parent_path', 'new_parent_path'] as $key) {
                if (\is_string($args[$key] ?? null)) {
                    $paths[] = $args[$key];
                }
            }

            // Batch calls name their paths one level down: `paths: [..]`
            // (file_download_begin) and `items: [{path}, ..]`
            // (file_set_important_part). Missing them here would leave every
            // batch entry outside the mount check.
            foreach (\is_array($args['paths'] ?? null) ? $args['paths'] : [] as $entry) {
                if (\is_string($entry)) {
                    $paths[] = $entry;
                }
            }

            foreach (\is_array($args['items'] ?? null) ? $args['items'] : [] as $item) {
                if (\is_array($item) && \is_string($item['path'] ?? null)) {
                    $paths[] = $item['path'];
                }
            }

            // A rename stays in place, so the source path is the whole story;
            // `new_name` is a basename, not a path, and joining it would only
            // produce a sibling of a path already checked.
            $req['paths'] = array_values(array_unique($paths));

            return $req;
        }

        if (($req['kind'] ?? null) !== 'dc') {
            return $req;
        }

        $op = $req['op'] ?? 'read';

        // Row id for read/update/delete.
        if (\in_array($op, ['read', 'update', 'delete'], true)) {
            $req['id'] = $this->extractId($args);
        }

        // Written fields for create/update (drives the voter and the field-level
        // alexf checks), keyed by column.
        if (\in_array($op, ['create', 'update'], true)) {
            $req['fields'] = $this->extractFields($args, (string) $req['table']);
        }

        return $req;
    }

    private function inferOperation(string $tool): string
    {
        if (str_ends_with($tool, '_create')) {
            return 'create';
        }
        if (str_ends_with($tool, '_update')) {
            return 'update';
        }
        if (str_ends_with($tool, '_delete')) {
            return 'delete';
        }
        // A write verb anywhere in the name beats the read default. The
        // suffix checks above miss names like "pages_create_tree", and
        // guessing "read" for something that writes is the one direction
        // this must never fail in.
        foreach (['create', 'update', 'delete'] as $verb) {
            if (str_contains($tool, '_'.$verb)) {
                return $verb;
            }
        }

        // Everything else in an entity group is a read (list/get/tree/types/palette/options/…).
        return 'read';
    }

    /**
     * @param array<string, mixed> $args
     */
    private function extractId(array $args): ?int
    {
        foreach (['id', 'row_id'] as $key) {
            if (isset($args[$key]) && is_numeric($args[$key])) {
                return (int) $args[$key];
            }
        }

        return null;
    }

    /**
     * Field map for alexf checks: the args minus control args, plus the keys
     * of a `fields` or `extras` object (the bundle's write tools accept either
     * flat args or such an object; a flat arg wins, as it does in the tools).
     * Every key arrives under its column name — see {@see ARG_COLUMNS} and
     * {@see NEGATED_ARGS}.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function extractFields(array $args, string $table): array
    {
        $raw = [];
        foreach (self::NESTED_FIELD_ARGS as $nested) {
            $inner = \is_object($args[$nested] ?? null) ? (array) $args[$nested] : ($args[$nested] ?? null);
            if (!\is_array($inner)) {
                continue;
            }
            unset($args[$nested]);
            foreach ($inner as $key => $value) {
                if (\is_string($key)) {
                    $raw[$key] = $value;
                }
            }
        }
        foreach ($args as $key => $value) {
            if (!\in_array($key, self::CONTROL_ARGS, true)) {
                $raw[$key] = $value;
            }
        }

        $fields = [];
        foreach ($raw as $key => $value) {
            if (isset(self::NEGATED_ARGS[$table][$key])) {
                $fields[self::NEGATED_ARGS[$table][$key]] = !(bool) $value;
            } else {
                $fields[self::ARG_COLUMNS[$table][$key] ?? $key] = $value;
            }
        }

        return $fields;
    }
}
