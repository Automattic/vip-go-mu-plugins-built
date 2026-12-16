<?php
/**
 * Personal-data export and erasure for actor-linked provenance records.
 *
 * Evidence chains must survive erasure: a publication event, an edit-log row,
 * a terms acceptance and a support record are the proof that something was
 * published and by whose authority.
 *
 * So erasure works at two speeds. Records this plugin may rewrite, the edit
 * log and the option-stored acceptances and support drafts, lose the account
 * reference and the free text the user wrote. The hash-chained publication
 * ledger is kept intact and the actor is redacted beside it, which keeps the
 * chain verifiable and still stops the account being named to anyone reading
 * the history.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

final class PersonalData
{
    private const GROUP = 'encypher-provenance';

    /** Rows handled per export or erase page. */
    private const PAGE_SIZE = 100;

    public static function register_hooks(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [self::class, 'register_exporter']);
        add_filter('wp_privacy_personal_data_erasers', [self::class, 'register_eraser']);
    }

    /**
     * @param array<string,mixed> $exporters
     * @return array<string,mixed>
     */
    public static function register_exporter(array $exporters): array
    {
        $exporters['encypher-provenance'] = [
            'exporter_friendly_name' => __('Encypher Provenance', 'encypher-provenance'),
            'callback' => [self::class, 'export'],
        ];

        return $exporters;
    }

    /**
     * @param array<string,mixed> $erasers
     * @return array<string,mixed>
     */
    public static function register_eraser(array $erasers): array
    {
        $erasers['encypher-provenance'] = [
            'eraser_friendly_name' => __('Encypher Provenance', 'encypher-provenance'),
            'callback' => [self::class, 'erase'],
        ];

        return $erasers;
    }

    /**
     * Export every record this plugin holds against one email address.
     *
     * Each page reads one bounded batch from the edit log and one from the
     * publication ledger, so a prolific editor's export completes across
     * several pages instead of one unbounded read.
     *
     * @return array{data:array<int,array<string,mixed>>,done:bool}
     */
    public static function export(string $email_address, int $page = 1): array
    {
        $user = get_user_by('email', $email_address);
        if (! $user) {
            return ['data' => [], 'done' => true];
        }

        $page = max(1, $page);
        $user_id = (int) $user->ID;
        $offset = ($page - 1) * self::PAGE_SIZE;

        $edits = self::edit_log_rows($user_id, $offset);
        $events = self::publication_event_rows($user_id, $offset);
        $rows = array_merge($edits, $events);
        if (1 === $page) {
            foreach (self::option_records($user_id, $email_address) as $item_id => $data) {
                $rows[] = ['item_id' => $item_id, 'data' => $data];
            }
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'group_id' => self::GROUP,
                'group_label' => __('Encypher provenance records', 'encypher-provenance'),
                'item_id' => $row['item_id'],
                'data' => $row['data'],
            ];
        }

        return [
            'data' => $items,
            'done' => count($edits) < self::PAGE_SIZE && count($events) < self::PAGE_SIZE,
        ];
    }

    /**
     * Erase what can be erased and say plainly what is kept.
     *
     * Publication events are hash-chained evidence of what was published and
     * on whose authority. Rewriting a row would break the chain and make a
     * lawful erasure indistinguishable from tampering, so the account link is
     * redacted beside the chain instead: the ledger keeps the row, an
     * append-only redaction event records the erasure, and every reader-facing
     * view resolves that actor to a pseudonym.
     *
     * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
     */
    public static function erase(string $email_address, int $page = 1): array
    {
        $user = get_user_by('email', $email_address);
        if (! $user) {
            return [
                'items_removed' => false,
                'items_retained' => false,
                'messages' => [],
                'done' => true,
            ];
        }

        $user_id = (int) $user->ID;
        $pseudonym = self::pseudonym($user_id);
        $page = max(1, $page);

        $edits_cleared = self::pseudonymize_edit_log($user_id);
        $removed = $edits_cleared;
        $retained = 0;
        if (1 === $page) {
            $removed += self::pseudonymize_option_records($user_id, $pseudonym);
            $redaction = class_exists(PublicationEventLog::class)
                ? PublicationEventLog::redact_actor($user_id, $pseudonym)
                : ['events_retained' => 0, 'recorded' => false];
            $retained = (int) $redaction['events_retained'];
        }

        $messages = [];
        if ($retained > 0) {
            $messages[] = __('Encypher keeps the publication evidence for these records, because it is the tamper-evident proof of what this site published and on whose authority. The account is no longer named: it now appears as an erased reference wherever the record is shown.', 'encypher-provenance');
        }

        return [
            'items_removed' => $removed > 0,
            'items_retained' => $retained > 0,
            'messages' => $messages,
            'done' => $edits_cleared < self::PAGE_SIZE,
        ];
    }

    /**
     * A stable, non-reversible stand-in for one WordPress user.
     */
    public static function pseudonym(int $user_id): string
    {
        $salt = (string) get_option('encypher_provenance_install_id', '');
        if ('' === $salt) {
            $salt = (string) home_url('/');
        }

        return 'erased-' . substr(hash('sha256', $salt . '|' . $user_id), 0, 16);
    }

    /**
     * One bounded page of this actor's edit-log rows.
     *
     * @return list<array{item_id:string,data:array<int,array{name:string,value:string}>}>
     */
    private static function edit_log_rows(int $user_id, int $offset): array
    {
        global $wpdb;

        $edit_log = self::edit_log_table();
        if (! is_object($wpdb) || '' === $edit_log) {
            return [];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- plugin-owned table name, values bound below.
        $found = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name; every value is bound.
                "SELECT id, post_id, action, created_at FROM {$edit_log} WHERE actor_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
                $user_id,
                self::PAGE_SIZE,
                $offset
            ),
            ARRAY_A
        );

        $rows = [];
        foreach (is_array($found) ? $found : [] as $row) {
            $rows[] = [
                'item_id' => 'encypher-edit-' . (int) ($row['id'] ?? 0),
                'data' => [
                    ['name' => __('Record', 'encypher-provenance'), 'value' => __('Content edit recorded for provenance', 'encypher-provenance')],
                    ['name' => __('Article', 'encypher-provenance'), 'value' => (string) ($row['post_id'] ?? '')],
                    ['name' => __('Action', 'encypher-provenance'), 'value' => (string) ($row['action'] ?? '')],
                    ['name' => __('Recorded', 'encypher-provenance'), 'value' => (string) ($row['created_at'] ?? '')],
                ],
            ];
        }

        return $rows;
    }

    /**
     * One bounded page of the publication events this actor appears in.
     *
     * @return list<array{item_id:string,data:array<int,array{name:string,value:string}>}>
     */
    private static function publication_event_rows(int $user_id, int $offset): array
    {
        if (! class_exists(PublicationEventLog::class)) {
            return [];
        }

        $rows = [];
        foreach (PublicationEventLog::events_for_actor($user_id, self::PAGE_SIZE, $offset) as $event) {
            $data = [
                ['name' => __('Record', 'encypher-provenance'), 'value' => __('Publication event recorded for provenance', 'encypher-provenance')],
                ['name' => __('Event', 'encypher-provenance'), 'value' => (string) $event['event_type']],
                ['name' => __('Article', 'encypher-provenance'), 'value' => (string) $event['post_id']],
                ['name' => __('Recorded', 'encypher-provenance'), 'value' => (string) $event['occurred_at']],
            ];
            if ('' !== (string) $event['reason_text']) {
                $data[] = ['name' => __('Reason you gave', 'encypher-provenance'), 'value' => (string) $event['reason_text']];
            }
            $rows[] = [
                'item_id' => 'encypher-publication-' . (int) $event['sequence'],
                'data' => $data,
            ];
        }

        return $rows;
    }

    /**
     * Terms acceptance, the Encypher account connection and support records,
     * all stored as options.
     *
     * @return array<string,array<int,array{name:string,value:string}>>
     */
    private static function option_records(int $user_id, string $email_address): array
    {
        $records = [];

        $tos = get_option('encypher_provenance_tos_acceptance', []);
        if (is_array($tos) && (int) ($tos['user_id'] ?? 0) === $user_id) {
            $records['encypher-tos'] = [
                ['name' => __('Record', 'encypher-provenance'), 'value' => __('Terms acceptance for the Encypher connection', 'encypher-provenance')],
                ['name' => __('Accepted', 'encypher-provenance'), 'value' => (string) ($tos['accepted_at'] ?? '')],
                ['name' => __('Version', 'encypher-provenance'), 'value' => (string) ($tos['version'] ?? '')],
            ];
        }

        // D13: every install reports the Encypher account it is connected to.
        // When that address is this person's, the connection record is theirs
        // and belongs in their export.
        $settings = get_option('encypher_provenance_settings', []);
        $account_email = is_array($settings) ? trim((string) ($settings['account_email'] ?? '')) : '';
        if ('' !== $account_email && 0 === strcasecmp($account_email, trim($email_address))) {
            $records['encypher-account-connection'] = [
                ['name' => __('Record', 'encypher-provenance'), 'value' => __('Encypher account this site is connected to', 'encypher-provenance')],
                ['name' => __('Account email', 'encypher-provenance'), 'value' => $account_email],
                ['name' => __('Connected', 'encypher-provenance'), 'value' => is_array($settings) ? (string) ($settings['connected_at'] ?? '') : ''],
                ['name' => __('Reported to Encypher', 'encypher-provenance'), 'value' => __('Sent with this site\'s install and status reports, together with the site address and the WordPress administrator email.', 'encypher-provenance')],
            ];
        }

        $consent = EnvironmentGuard::upload_consent();
        if (null !== $consent && $consent['user_id'] === $user_id) {
            $records['encypher-upload-consent'] = [
                ['name' => __('Record', 'encypher-provenance'), 'value' => __('Consent to upload complete media files', 'encypher-provenance')],
                ['name' => __('Recorded', 'encypher-provenance'), 'value' => $consent['at']],
                ['name' => __('Version', 'encypher-provenance'), 'value' => $consent['version']],
            ];
        }

        foreach (self::support_records($user_id) as $key => $record) {
            $payload = is_array($record['payload'] ?? null) ? $record['payload'] : [];
            $records['encypher-support-' . sanitize_key((string) $key)] = [
                ['name' => __('Record', 'encypher-provenance'), 'value' => __('Support request', 'encypher-provenance')],
                ['name' => __('Category', 'encypher-provenance'), 'value' => (string) ($payload['category'] ?? '')],
                ['name' => __('Subject', 'encypher-provenance'), 'value' => (string) ($payload['subject'] ?? '')],
                ['name' => __('Message', 'encypher-provenance'), 'value' => (string) ($payload['message'] ?? '')],
                ['name' => __('Reference', 'encypher-provenance'), 'value' => (string) ($record['submission_id'] ?? '')],
            ];
        }

        return $records;
    }

    /**
     * The support-request records stored for one user on this site.
     *
     * Support drafts are kept per site and per author, so the account's own
     * option holds every record this user submitted.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function support_records(int $user_id): array
    {
        $stored = get_option(self::support_option_key($user_id), '');
        $records = is_string($stored) && '' !== $stored ? json_decode($stored, true) : [];
        if (! is_array($records)) {
            return [];
        }

        $found = [];
        foreach ($records as $key => $record) {
            if (is_array($record)) {
                $found[(string) $key] = $record;
            }
        }

        return $found;
    }

    /**
     * The option name holding one user's support records on this site.
     */
    private static function support_option_key(int $user_id): string
    {
        $blog_id = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;

        return 'encypher_support_drafts_' . $blog_id . '_' . $user_id;
    }

    /**
     * Drop the actor reference from one batch of edit-log rows.
     *
     * The edit log is an unsigned local convenience index, not the
     * tamper-evident record, so the account reference can simply go. The batch
     * is bounded: a site with a long history erases across several pages
     * rather than in one statement that locks the table.
     */
    private static function pseudonymize_edit_log(int $user_id): int
    {
        global $wpdb;

        $table = self::edit_log_table();
        if (! is_object($wpdb) || '' === $table) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- plugin-owned table name, values bound below.
        $updated = $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name; every value is bound.
                "UPDATE {$table} SET actor_id = 0 WHERE actor_id = %d LIMIT %d",
                $user_id,
                self::PAGE_SIZE
            )
        );

        return is_numeric($updated) ? (int) $updated : 0;
    }

    /**
     * Drop the actor reference from option-stored records.
     */
    private static function pseudonymize_option_records(int $user_id, string $pseudonym): int
    {
        $changed = 0;

        $tos = get_option('encypher_provenance_tos_acceptance', []);
        if (is_array($tos) && (int) ($tos['user_id'] ?? 0) === $user_id) {
            $tos['user_id'] = 0;
            $tos['actor_label'] = $pseudonym;
            update_option('encypher_provenance_tos_acceptance', $tos);
            $changed++;
        }

        $consent = EnvironmentGuard::upload_consent();
        if (null !== $consent && $consent['user_id'] === $user_id) {
            update_option(
                EnvironmentGuard::UPLOAD_CONSENT_OPTION,
                [
                    'version' => $consent['version'],
                    'user_id' => 0,
                    'at' => $consent['at'],
                    'actor_label' => $pseudonym,
                ],
                false
            );
            $changed++;
        }

        $support = self::support_records($user_id);
        if ([] !== $support) {
            // The record is one user's own submission, held only until the
            // draft expires, so it is deleted outright rather than kept.
            delete_option(self::support_option_key($user_id));
            $changed += count($support);
        }

        return $changed;
    }

    private static function edit_log_table(): string
    {
        global $wpdb;

        return is_object($wpdb) ? $wpdb->prefix . 'encypher_edit_log' : '';
    }
}
