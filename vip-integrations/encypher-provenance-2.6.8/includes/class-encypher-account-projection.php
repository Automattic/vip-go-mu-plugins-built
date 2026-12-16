<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only projection of the server /account response.
 *
 * The Encypher account endpoint owns Publisher Program membership, signer
 * attribution and the capability bundle. WordPress stores what the server
 * sent and displays nothing else: a field the server omits stays omitted, and
 * a failed lookup reads as unavailable rather than as a plan restriction.
 */
final class AccountProjection
{
    public const OPTION_KEY = 'encypher_provenance_account_projection';

    /**
     * Publisher Program states the server reports. Joining takes one screen
     * in the dashboard, so there is no application in between: a site is not
     * a member, holds (or held) a membership, or works under a signed
     * agreement that replaces the Program Terms.
     */
    public const PROGRAM_STATUSES = [
        'not_applied',
        'approved',
        'signed_agreement',
    ];

    /** Grant states the server reports for a membership. */
    public const GRANT_STATUSES = ['active', 'scheduled', 'expired', 'suspended', 'revoked'];

    /** Why a membership is not active right now. */
    public const LAPSE_REASONS = ['expired', 'suspended', 'revoked', 'domain_unverified', 'left'];

    /** Terms-page notice variants the server renders. */
    public const AI_NOTICE_VARIANTS = ['standard', 'no_ai_use'];

    /** Longest notice text the plugin will write into a page. */
    public const AI_NOTICE_MAX_LENGTH = 10000;

    /** Unlock routes the server can report for a capability it has not granted. */
    public const OFFER_KINDS = ['program', 'paid_add_on', 'enterprise', 'message_only'];

    /** How a paid add-on is bought, when the server says. */
    public const PURCHASE_TYPES = ['one_time', 'subscription'];

    /**
     * Accelerated Archive Pass sizes and the archive signatures each grants.
     *
     * The server sells the pass and owns its price. These figures are what a
     * size covers, which is what a publisher needs to choose between them and
     * to read the figures the server reports back.
     */
    public const ARCHIVE_PASS_SIGNATURES = ['standard' => 2000000, 'large' => 20000000];

    /** Days a pass holds priority archive capacity, counted from purchase. */
    public const ARCHIVE_PASS_DAYS = 90;

    /** Where a publisher reaches Encypher when only a conversation unlocks a control. */
    public const CONTACT_URL = 'https://encypher.com/contact';

    /**
     * Persist the Program and signer-attribution parts of an /account response.
     *
     * Called from the one place that reads /account. Sections the server did
     * not send are removed rather than retained, so a revoked grant or a
     * failed Program lookup never keeps showing yesterday's membership.
     *
     * @param array<string,mixed> $account Normalized account response data.
     */
    public static function store(array $account): void
    {
        if (! function_exists('update_option')) {
            return;
        }
        $projection = [];
        $program = self::normalize_publisher_program($account['publisher_program'] ?? null);
        if (null !== $program) {
            $projection['publisher_program'] = $program;
        }
        $attribution = self::normalize_signer_attribution($account['signer_attribution'] ?? null);
        if (null !== $attribution) {
            $projection['signer_attribution'] = $attribution;
        }
        $entitlements = isset($account['wordpress_entitlements']) && is_array($account['wordpress_entitlements'])
            ? $account['wordpress_entitlements']
            : [];
        $offers = self::normalize_offers($entitlements['offers'] ?? null);
        if (null !== $offers) {
            $projection['offers'] = $offers;
        }

        if ([] === $projection) {
            self::clear();
            return;
        }
        update_option(self::OPTION_KEY, $projection, false);
        // The Terms-page notice follows the text the server just reported.
        if (function_exists('do_action')) {
            do_action('encypher_provenance_account_projection_updated');
        }
    }

    public static function clear(): void
    {
        if (function_exists('delete_option')) {
            delete_option(self::OPTION_KEY);
        }
    }

    /**
     * Publisher Program state as last reported, or null when the server did
     * not send one.
     *
     * @return array<string,mixed>|null
     */
    public static function publisher_program(): ?array
    {
        $stored = self::stored();
        return isset($stored['publisher_program']) && is_array($stored['publisher_program'])
            ? $stored['publisher_program']
            : null;
    }

    /**
     * Who signs this site's content, or null when the server did not say.
     *
     * @return array{mode:string,display_name:string,verified:bool}|null
     */
    public static function signer_attribution(): ?array
    {
        $stored = self::stored();
        return isset($stored['signer_attribution']) && is_array($stored['signer_attribution'])
            ? $stored['signer_attribution']
            : null;
    }

    /**
     * The server's unlock route per capability it has not granted, or null
     * when the server did not send an offers map.
     *
     * @return array<string,array<string,string>>|null
     */
    public static function offers(): ?array
    {
        $stored = self::stored();
        return isset($stored['offers']) && is_array($stored['offers'])
            ? $stored['offers']
            : null;
    }

    /**
     * Signing allowance for this account from the stored usage/quota snapshot,
     * or null when no measured figures exist.
     *
     * @return array{used:int,limit:int,remaining:?int,is_unlimited:bool,reset_date:string}|null
     */
    public static function usage(): ?array
    {
        if (! function_exists('get_option')) {
            return null;
        }
        $settings = get_option('encypher_provenance_settings', []);
        if (! is_array($settings)) {
            return null;
        }
        return self::normalize_usage($settings['usage'] ?? null);
    }

    /**
     * Archive allowance for this account, or null when the server reported
     * none.
     *
     * Archive signing is metered separately from everyday publishing, so a
     * spent archive allowance never reads as a spent signing allowance.
     *
     * @return array{used:int,limit:int,remaining:int,reset_date:string}|null
     */
    public static function archive_usage(): ?array
    {
        if (! function_exists('get_option')) {
            return null;
        }
        $settings = get_option('encypher_provenance_settings', []);
        if (! is_array($settings)) {
            return null;
        }
        $usage = isset($settings['usage']) && is_array($settings['usage']) ? $settings['usage'] : [];
        return self::normalize_archive_usage($usage['archive_signatures'] ?? null);
    }

    /**
     * Reduce the server's archive_signatures metric to measured figures.
     *
     * @param mixed $raw
     * @return array{used:int,limit:int,remaining:int,reset_date:string}|null
     */
    public static function normalize_archive_usage($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $limit = isset($raw['limit']) ? (int) $raw['limit'] : 0;
        if ($limit <= 0) {
            return null;
        }
        $used = max(0, isset($raw['used']) ? (int) $raw['used'] : 0);
        $remaining = isset($raw['remaining']) ? max(0, (int) $raw['remaining']) : max(0, $limit - $used);
        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => $remaining,
            'reset_date' => self::sanitize_timestamp($raw['reset_date'] ?? null),
        ];
    }

    /**
     * The Accelerated Archive Pass this account holds, or null when the
     * server reported none.
     *
     * A pass is bought once and covers a fixed number of archive signatures
     * for a fixed number of days. The server grants it, spends it and reports
     * what is left; WordPress only shows those figures.
     *
     * @return array{pass:string,granted:int,used:int,remaining:int,expires_at:string}|null
     */
    public static function accelerated_archive_pass(): ?array
    {
        if (! function_exists('get_option')) {
            return null;
        }
        $settings = get_option('encypher_provenance_settings', []);
        if (! is_array($settings)) {
            return null;
        }
        $usage = isset($settings['usage']) && is_array($settings['usage']) ? $settings['usage'] : [];
        return self::normalize_archive_pass($usage['accelerated_archive_pass'] ?? null);
    }

    /**
     * Reduce the server's accelerated_archive_pass record to measured
     * figures. A record naming a size this plugin does not know, or granting
     * nothing, reads as no pass rather than as an empty one.
     *
     * @param mixed $raw
     * @return array{pass:string,granted:int,used:int,remaining:int,expires_at:string}|null
     */
    public static function normalize_archive_pass($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $size = is_string($raw['pass'] ?? null) ? self::sanitize_machine_value($raw['pass']) : '';
        $granted = isset($raw['granted']) ? (int) $raw['granted'] : 0;
        if (! isset(self::ARCHIVE_PASS_SIGNATURES[$size]) || $granted <= 0) {
            return null;
        }
        $used = min($granted, max(0, isset($raw['used']) ? (int) $raw['used'] : 0));
        return [
            'pass' => $size,
            'granted' => $granted,
            'used' => $used,
            'remaining' => isset($raw['remaining'])
                ? min($granted, max(0, (int) $raw['remaining']))
                : $granted - $used,
            'expires_at' => self::sanitize_timestamp($raw['expires_at'] ?? null),
        ];
    }

    /**
     * Where a pass stands: still usable, spent, or past its last day.
     *
     * An expiry the server did not name is not treated as passed, so a
     * missing date never reads as an ended pass.
     *
     * @param array<string,mixed>|null $pass
     * @return string One of active|used_up|expired, or '' when there is no pass.
     */
    public static function archive_pass_state(?array $pass): string
    {
        if (null === $pass) {
            return '';
        }
        $expires_at = is_string($pass['expires_at'] ?? null) ? $pass['expires_at'] : '';
        $expires = '' === $expires_at ? 0 : (int) strtotime($expires_at);
        if ($expires > 0 && $expires <= time()) {
            return 'expired';
        }
        return (int) ($pass['remaining'] ?? 0) > 0 ? 'active' : 'used_up';
    }

    /**
     * @return array<string,mixed>
     */
    private static function stored(): array
    {
        if (! function_exists('get_option')) {
            return [];
        }
        $stored = get_option(self::OPTION_KEY, []);
        return is_array($stored) ? $stored : [];
    }

    /**
     * Normalize the server's publisher_program object. Returns null when the
     * server omitted it or sent something unusable (D2 fails closed).
     *
     * @param mixed $raw
     * @return array<string,mixed>|null
     */
    public static function normalize_publisher_program($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $status = is_string($raw['status'] ?? null) ? trim($raw['status']) : '';
        if (! in_array($status, self::PROGRAM_STATUSES, true)) {
            return null;
        }

        $grant_status = is_string($raw['grant_status'] ?? null) ? trim($raw['grant_status']) : '';
        $lapse_reason = is_string($raw['lapse_reason'] ?? null) ? trim($raw['lapse_reason']) : '';
        $schema_version = isset($raw['schema_version']) && is_numeric($raw['schema_version'])
            ? (int) $raw['schema_version']
            : 1;
        $benefits = [];
        if (isset($raw['benefits']) && is_array($raw['benefits'])) {
            foreach ($raw['benefits'] as $benefit) {
                if (is_string($benefit) && '' !== trim($benefit)) {
                    $benefits[] = self::sanitize_machine_value($benefit);
                }
            }
            $benefits = array_values(array_unique(array_filter($benefits)));
        }

        $member = true === ($raw['member'] ?? false);
        return [
            'schema_version' => $schema_version,
            'status' => $status,
            'member' => $member,
            'grant_status' => in_array($grant_status, self::GRANT_STATUSES, true) ? $grant_status : '',
            'lapse_reason' => in_array($lapse_reason, self::LAPSE_REASONS, true) ? $lapse_reason : '',
            'effective_from' => self::sanitize_timestamp($raw['effective_from'] ?? null),
            'expires_at' => self::sanitize_timestamp($raw['expires_at'] ?? null),
            'benefits' => $benefits,
            'includes_organizational_identity' => true === ($raw['includes_organizational_identity'] ?? false),
            'apply_url' => self::sanitize_dashboard_url($raw['apply_url'] ?? null),
            'manage_url' => self::sanitize_dashboard_url($raw['manage_url'] ?? null),
            'terms_update_required' => true === ($raw['terms_update_required'] ?? false),
            'acceptance_required' => true === ($raw['acceptance_required'] ?? false),
            // Only a member publishes the notice; anything else never writes one.
            'ai_notice' => $member ? self::normalize_ai_notice($raw['ai_notice'] ?? null) : null,
        ];
    }

    /**
     * Normalize the server-rendered Terms-page notice.
     *
     * The text is written into a public page, so the notice is kept only when
     * every field is well formed and the text hashes to the SHA-256 the server
     * reported. Anything else reads as no notice at all.
     *
     * @param mixed $raw
     * @return array{version:string,variant:string,sha256:string,text:string}|null
     */
    public static function normalize_ai_notice($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $version = is_string($raw['version'] ?? null) ? $raw['version'] : '';
        $variant = is_string($raw['variant'] ?? null) ? $raw['variant'] : '';
        $sha256 = is_string($raw['sha256'] ?? null) ? $raw['sha256'] : '';
        $text = is_string($raw['text'] ?? null) ? $raw['text'] : '';
        if (
            1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,31}\z/D', $version)
            || ! in_array($variant, self::AI_NOTICE_VARIANTS, true)
            || 1 !== preg_match('/\A[0-9a-f]{64}\z/D', $sha256)
            || '' === trim($text)
            || strlen($text) > self::AI_NOTICE_MAX_LENGTH
            || ! hash_equals($sha256, hash('sha256', $text))
        ) {
            return null;
        }
        return [
            'version' => $version,
            'variant' => $variant,
            'sha256' => $sha256,
            'text' => $text,
        ];
    }

    /**
     * The Terms-page notice as last reported, or null when there is none to
     * publish.
     *
     * @return array{version:string,variant:string,sha256:string,text:string}|null
     */
    public static function ai_notice(): ?array
    {
        $program = self::publisher_program();
        return null !== $program ? self::normalize_ai_notice($program['ai_notice'] ?? null) : null;
    }

    /**
     * Whether the server reported this site as a Program member right now.
     *
     * @param array<string,mixed>|null $program
     */
    public static function is_member(?array $program): bool
    {
        return null !== $program && true === ($program['member'] ?? false);
    }

    /**
     * Normalize `wordpress_entitlements.offers`: the server's unlock route and
     * optional locked-control sentence for each denied capability. An unknown
     * kind fails to the contact route and never retains purchase fields.
     *
     * @param mixed $raw
     * @return array<string,array<string,string>>|null
     */
    public static function normalize_offers($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $offers = [];
        foreach ($raw as $capability => $offer) {
            if (! is_string($capability) || ! is_array($offer)) {
                continue;
            }
            $capability = self::sanitize_machine_value($capability);
            if ('' === $capability) {
                continue;
            }
            $reported_kind = is_string($offer['kind'] ?? null) ? trim($offer['kind']) : '';
            $kind = in_array($reported_kind, self::OFFER_KINDS, true) ? $reported_kind : 'enterprise';
            $normalized = [
                'kind' => $kind,
                'add_on_id' => '',
                'purchase_type' => '',
                'purchase_url' => '',
                'contact_url' => '',
            ];
            if ('paid_add_on' === $kind) {
                $normalized['add_on_id'] = self::sanitize_machine_id($offer['add_on_id'] ?? null);
                $normalized['purchase_type'] = self::sanitize_purchase_type($offer['purchase_type'] ?? null);
                $normalized['purchase_url'] = self::sanitize_dashboard_url($offer['purchase_url'] ?? null);
            } elseif ('enterprise' === $kind) {
                $normalized['contact_url'] = self::sanitize_dashboard_url($offer['contact_url'] ?? null);
            }
            $message = self::normalize_offer_message($offer['message'] ?? null);
            if ('' !== $message) {
                $normalized['message'] = $message;
            }
            $offers[$capability] = $normalized;
        }

        return $offers;
    }

    /**
     * @param mixed $raw
     * @return array{mode:string,display_name:string,verified:bool}|null
     */
    public static function normalize_signer_attribution($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $mode = is_string($raw['mode'] ?? null) ? trim($raw['mode']) : '';
        if (! in_array($mode, ['organization', 'encypher'], true)) {
            return null;
        }
        $display_name = is_string($raw['display_name'] ?? null) ? trim($raw['display_name']) : '';
        return [
            'mode' => $mode,
            'display_name' => function_exists('sanitize_text_field')
                ? sanitize_text_field($display_name)
                : $display_name,
            'verified' => true === ($raw['verified'] ?? false),
        ];
    }

    /**
     * Reduce a stored usage snapshot to measured signing figures. Returns null
     * unless a limit or an unlimited allowance was actually reported.
     *
     * @param mixed $raw
     * @return array{used:int,limit:int,remaining:?int,is_unlimited:bool,reset_date:string}|null
     */
    public static function normalize_usage($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $calls = isset($raw['api_calls']) && is_array($raw['api_calls']) ? $raw['api_calls'] : null;
        if (null === $calls) {
            return null;
        }
        $unlimited = true === ($calls['is_unlimited'] ?? false);
        $limit = isset($calls['limit']) ? (int) $calls['limit'] : 0;
        if (! $unlimited && $limit <= 0) {
            return null;
        }
        $used = max(0, isset($calls['used']) ? (int) $calls['used'] : 0);
        return [
            'used' => $used,
            'limit' => $unlimited ? 0 : $limit,
            'remaining' => $unlimited ? null : max(0, $limit - $used),
            'is_unlimited' => $unlimited,
            'reset_date' => self::sanitize_timestamp($calls['reset_date'] ?? null),
        ];
    }

    /**
     * Collapse the reported Program status and membership into the single
     * state the plan card shows.
     *
     * Membership is authoritative: a membership whose benefits are off for
     * this site reads as lapsed, never as a current member. A member who has
     * Program Terms to accept reads as acceptance_required. A missing
     * projection reads as unknown, never as "not a member".
     *
     * @param array<string,mixed>|null $program
     * @return string One of member|acceptance_required|lapsed|not_applied|signed_agreement|unknown
     */
    public static function program_state(?array $program): string
    {
        if (null === $program) {
            return 'unknown';
        }
        $status = is_string($program['status'] ?? null) ? $program['status'] : '';
        if ('signed_agreement' === $status) {
            return 'signed_agreement';
        }
        if (true === ($program['member'] ?? false)) {
            return true === ($program['acceptance_required'] ?? false) || true === ($program['terms_update_required'] ?? false)
                ? 'acceptance_required'
                : 'member';
        }
        if ('approved' === $status) {
            return 'lapsed';
        }
        return 'not_applied' === $status ? 'not_applied' : 'unknown';
    }

    /**
     * Why a membership is not active for this site, and the one thing that
     * fixes it. Returns an empty reason for every state that is not lapsed, so
     * a caller can use this without first testing the state.
     *
     * The server names the cause; WordPress only turns it into a sentence. An
     * unnamed cause asks the publisher to open their membership rather than
     * guessing why it stopped. A membership that ended (expired or left) is
     * rejoined, never renewed.
     *
     * @param array<string,mixed>|null $program Publisher Program projection.
     * @return array{reason:string,message:string,action_label:string,action_url:string}
     */
    public static function lapse_guidance(?array $program): array
    {
        if ('lapsed' !== self::program_state($program)) {
            return ['reason' => '', 'message' => '', 'action_label' => '', 'action_url' => ''];
        }

        $reason = is_string($program['lapse_reason'] ?? null) ? $program['lapse_reason'] : '';
        $manage_url = (string) ($program['manage_url'] ?? '');
        $apply_url = (string) ($program['apply_url'] ?? '');
        $messages = [
            'expired' => [
                __('Your membership has ended. Rejoin to switch these features back on.', 'encypher-provenance'),
                __('Rejoin the Publisher Program', 'encypher-provenance'),
                $apply_url,
            ],
            'left' => [
                __('You left the Publisher Program. Rejoin at any time to switch these features back on.', 'encypher-provenance'),
                __('Rejoin', 'encypher-provenance'),
                $apply_url,
            ],
            'suspended' => [
                __('Encypher has paused your membership. Contact Encypher to sort it out.', 'encypher-provenance'),
                __('Contact Encypher', 'encypher-provenance'),
                self::CONTACT_URL,
            ],
            'revoked' => [
                __('Your membership has been withdrawn. Contact Encypher if you think this is wrong.', 'encypher-provenance'),
                __('Contact Encypher', 'encypher-provenance'),
                self::CONTACT_URL,
            ],
            'domain_unverified' => [
                __('Encypher can no longer confirm that you control this site, so its membership benefits are paused. Prove the site again in the Encypher dashboard.', 'encypher-provenance'),
                __('Prove this site', 'encypher-provenance'),
                $manage_url,
            ],
        ];

        if (! isset($messages[$reason])) {
            return [
                'reason' => '',
                'message' => __('This site is not a member right now. Open your membership to see what it needs.', 'encypher-provenance'),
                'action_label' => '' === $manage_url ? '' : __('Manage your membership', 'encypher-provenance'),
                'action_url' => $manage_url,
            ];
        }

        [$message, $action_label, $action_url] = $messages[$reason];

        return [
            'reason' => $reason,
            'message' => $message,
            'action_label' => '' === $action_url ? '' : $action_label,
            'action_url' => $action_url,
        ];
    }

    /**
     * Resolve why a paid control is or is not available, without naming a plan
     * or tier. Pure so the calling screen stays a template.
     *
     * The server owns the unlock route. Its `offers` entry decides whether a
     * control is free with the Publisher Program, sold as an add-on, or only
     * reachable through a conversation; WordPress never infers a price or a
     * purchase address of its own. An add-on the server sells once rather
     * than monthly offers a Buy action and says so, so nothing on the screen
     * suggests a subscription to cancel.
     *
     * @param string                   $capability           Capability constant.
     * @param bool                     $allowed              Current server grant.
     * @param array<string,mixed>|null $program              Publisher Program projection.
     * @param bool                     $entitlements_known   Whether a current capability projection exists.
     * @param bool                     $site_connected       Whether a credential is stored for this site.
     * @param array<string,mixed>|null $offers               Server offers map, or null when the server sent none.
     * @return array{state:string,purchase_type:string,reason:string,action_label:string,action_url:string}
     */
    public static function control_access(
        string $capability,
        bool $allowed,
        ?array $program,
        bool $entitlements_known,
        bool $site_connected = true,
        ?array $offers = null
    ): array {
        if ($allowed) {
            return ['state' => 'granted', 'purchase_type' => '', 'reason' => '', 'action_label' => '', 'action_url' => ''];
        }

        if (! $site_connected) {
            return [
                'state' => 'disconnected',
                'purchase_type' => '',
                'reason' => __('Connect this site first. Encypher tells the plugin what your account includes once the site is connected.', 'encypher-provenance'),
                'action_label' => '',
                'action_url' => '',
            ];
        }

        if (! $entitlements_known) {
            return [
                'state' => 'unknown',
                'purchase_type' => '',
                'reason' => __('We could not check what your account includes. Check the API connection, then reload this page.', 'encypher-provenance'),
                'action_label' => '',
                'action_url' => '',
            ];
        }

        $offer = null !== $offers && isset($offers[$capability]) && is_array($offers[$capability])
            ? $offers[$capability]
            : [];
        $kind = is_string($offer['kind'] ?? null) ? $offer['kind'] : '';
        if ('' !== $kind && ! in_array($kind, self::OFFER_KINDS, true)) {
            $kind = 'enterprise';
        }
        $message = self::normalize_offer_message($offer['message'] ?? null);
        $benefits = null !== $program && isset($program['benefits']) && is_array($program['benefits'])
            ? $program['benefits']
            : [];
        if ('program' === $kind || ('' === $kind && in_array($capability, $benefits, true))) {
            $program_access = self::program_offer_access($program);
            $program_state = self::program_state($program);
            if (
                '' !== $message
                && ! in_array($program_state, ['member', 'acceptance_required', 'signed_agreement', 'lapsed'], true)
            ) {
                $program_access['reason'] = $message;
            }
            return $program_access;
        }

        if ('paid_add_on' === $kind) {
            $purchase_url = (string) ($offer['purchase_url'] ?? '');
            $one_time = 'one_time' === self::sanitize_purchase_type($offer['purchase_type'] ?? null);
            return [
                'state' => 'paid_add_on',
                'purchase_type' => $one_time ? 'one_time' : '',
                'reason' => '' !== $message
                    ? $message
                    : ($one_time
                        ? __('Available as a paid add-on, bought once.', 'encypher-provenance')
                        : __('Available as a paid add-on.', 'encypher-provenance')),
                'action_label' => '' === $purchase_url
                    ? ''
                    : ($one_time ? __('Buy', 'encypher-provenance') : __('Subscribe', 'encypher-provenance')),
                'action_url' => $purchase_url,
            ];
        }

        if ('enterprise' === $kind) {
            $contact_url = (string) ($offer['contact_url'] ?? '');
            $contact_url = '' === $contact_url ? self::CONTACT_URL : $contact_url;
            return [
                'state' => 'enterprise',
                'purchase_type' => '',
                'reason' => '' !== $message ? $message : __('Available on Enterprise. Talk to Encypher to add it.', 'encypher-provenance'),
                'action_label' => __('Contact us', 'encypher-provenance'),
                'action_url' => $contact_url,
            ];
        }

        if ('message_only' === $kind) {
            return [
                'state' => 'message_only',
                'purchase_type' => '',
                'reason' => '' !== $message ? $message : __('Your account does not currently include this.', 'encypher-provenance'),
                'action_label' => '',
                'action_url' => '',
            ];
        }

        return [
            'state' => 'unavailable',
            'purchase_type' => '',
            'reason' => '' !== $message ? $message : __('Your account does not currently include this.', 'encypher-provenance'),
            'action_label' => '',
            'action_url' => '',
        ];
    }

    /**
     * The Publisher Program route to a capability the Program grants, stated
     * from the membership state the server last reported.
     *
     * @param array<string,mixed>|null $program
     * @return array{state:string,purchase_type:string,reason:string,action_label:string,action_url:string}
     */
    private static function program_offer_access(?array $program): array
    {
        $state = self::program_state($program);
        if ('member' === $state || 'acceptance_required' === $state) {
            return [
                'state' => 'unknown',
                'purchase_type' => '',
                'reason' => __('The Publisher Program includes this, but the latest account authorization has not arrived. Check the API connection, then reload this page.', 'encypher-provenance'),
                'action_label' => '',
                'action_url' => '',
            ];
        }
        if ('signed_agreement' === $state) {
            // A signed agreement replaces the Program Terms, so the site is
            // never sent to the Program signup.
            return [
                'state' => 'unavailable',
                'purchase_type' => '',
                'reason' => __('Your signed agreement with Encypher sets what this site includes. Contact Encypher to change it.', 'encypher-provenance'),
                'action_label' => __('Contact Encypher', 'encypher-provenance'),
                'action_url' => self::CONTACT_URL,
            ];
        }
        if ('lapsed' === $state) {
            $lapse = self::lapse_guidance($program);
            return [
                'state' => 'program',
                'purchase_type' => '',
                'reason' => __('Included with the Publisher Program.', 'encypher-provenance') . ' ' . $lapse['message'],
                'action_label' => $lapse['action_label'],
                'action_url' => $lapse['action_url'],
            ];
        }
        $url = null === $program ? '' : (string) ($program['apply_url'] ?? '');
        return [
            'state' => 'program',
            'purchase_type' => '',
            'reason' => __('Included with the Publisher Program, which is free to join.', 'encypher-provenance'),
            'action_label' => '' === $url ? '' : __('Join the Publisher Program', 'encypher-provenance'),
            'action_url' => $url,
        ];
    }

    /**
     * Publisher-facing name for a capability. Machine names are never shown.
     */
    public static function benefit_label(string $capability): string
    {
        $labels = [
            Capabilities::WHITE_LABEL => __('Your own logo on reader popups', 'encypher-provenance'),
            Capabilities::MANIFEST_VIEWER => __('Signed record inspector', 'encypher-provenance'),
            Capabilities::BULK_OPERATIONS => __('Bulk signing and bulk retries', 'encypher-provenance'),
            Capabilities::SEGMENT_RIGHTS => __('Usage rights on individual text blocks', 'encypher-provenance'),
            Capabilities::ADVANCED_ANALYTICS => __('Organization analytics', 'encypher-provenance'),
            Capabilities::ADVANCED_SIGNING => __('Advanced signing options', 'encypher-provenance'),
            Capabilities::MULTISITE => __('Multisite network signing', 'encypher-provenance'),
            Capabilities::LOCAL_HASH_SIGNING => __('Local media hashing', 'encypher-provenance'),
            Capabilities::BYOK => __('Bring your own signing key', 'encypher-provenance'),
            Capabilities::TRUSTMARK_WATERMARK => __('Watermarking', 'encypher-provenance'),
            Capabilities::AUDIO_WATERMARK => __('Watermarking', 'encypher-provenance'),
            Capabilities::VIDEO_WATERMARK => __('Watermarking', 'encypher-provenance'),
            Capabilities::ACCELERATED_ARCHIVE => __('Faster archive signing', 'encypher-provenance'),
        ];
        return $labels[$capability] ?? '';
    }

    /**
     * The Publisher Program benefit that is not a WordPress capability: the
     * CAWG organizational identity certificate, which puts the newsroom's own
     * verified name on its signatures.
     */
    public static function organizational_identity_label(): string
    {
        return __('Your organization\'s verified name on signatures (CAWG identity)', 'encypher-provenance');
    }

    /**
     * Whether the Program as last reported includes the CAWG organizational
     * identity certificate.
     *
     * @param array<string,mixed>|null $program
     */
    public static function program_includes_organizational_identity(?array $program): bool
    {
        return null !== $program && true === ($program['includes_organizational_identity'] ?? false);
    }

    /** @param mixed $value */
    private static function normalize_offer_message($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $value = sanitize_text_field($value);
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        return $length >= 1 && $length <= 280 ? $value : '';
    }

    /**
     * @param mixed $value
     */
    private static function sanitize_timestamp($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $value = trim($value);
        if ('' === $value || false === strtotime($value)) {
            return '';
        }
        return gmdate('c', (int) strtotime($value));
    }

    /**
     * @param mixed $value
     */
    private static function sanitize_dashboard_url($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $value = trim($value);
        if ('' === $value) {
            return '';
        }
        $parts = wp_parse_url($value);
        if (! is_array($parts) || 'https' !== ($parts['scheme'] ?? '') || '' === (string) ($parts['host'] ?? '')) {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        return function_exists('esc_url_raw') ? esc_url_raw($value) : $value;
    }

    private static function sanitize_machine_value(string $value): string
    {
        return (string) preg_replace('/[^a-z0-9_]/', '', strtolower(trim($value)));
    }

    /**
     * How the server says an add-on is bought. A type it did not name, or
     * one this plugin does not know, reads as unstated rather than guessed.
     *
     * @param mixed $value
     */
    private static function sanitize_purchase_type($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $value = self::sanitize_machine_value($value);
        return in_array($value, self::PURCHASE_TYPES, true) ? $value : '';
    }

    /**
     * A server-issued identifier such as an add-on id, kept as an opaque
     * token. Anything outside the safe set is dropped rather than displayed.
     *
     * @param mixed $value
     */
    private static function sanitize_machine_id($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $value = trim($value);
        return 1 === preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D', $value) ? $value : '';
    }
}
