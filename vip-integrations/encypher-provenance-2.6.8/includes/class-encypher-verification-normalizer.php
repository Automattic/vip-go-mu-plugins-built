<?php
/**
 * Verification Normalizer
 *
 * Maps the provenance report payload produced by
 * Rest::handle_provenance_request() into the display sections consumed by
 * templates/provenance-report.php.
 *
 * Two design rules.
 *
 * ONE VERDICT. The trust banner reads the canonical `reader_verdict` through
 * \EncypherProvenance\ReaderVerdict and nothing else. It does not inspect
 * `valid`, `tampered`, `validated`, or any signer field to decide a verdict: the
 * report, the reader badge, the dialog, and the admin screens must agree about
 * the same bytes, and they can only do that by reading one answer. When no live
 * verdict is available the report falls closed to the same conservative local
 * pre-check state the badge uses, never to a positive one.
 *
 * READER-READABLE FACTS. Everything below the banner is descriptive, and it
 * is descriptive only when the verdict says the manifest validated. Rights read
 * out of an unvalidated manifest are an unproven claim about how a work may be
 * used, so they are omitted rather than shown with a caveat. The raw payload is
 * still available, but as an explicit technical disclosure rather than as the
 * primary content of the page.
 *
 * Lives in the GLOBAL namespace because the (non-namespaced) report template
 * references it as a bare `Encypher_Verification_Normalizer`.
 *
 * @package EncypherProvenance
 */

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-reader-verdict.php';
require_once __DIR__ . '/class-encypher-provenance-carrier.php';
require_once __DIR__ . '/class-encypher-content-status.php';

use EncypherProvenance\ContentStatus;
use EncypherProvenance\ProvenanceCarrier;
use EncypherProvenance\ReaderVerdict;

class Encypher_Verification_Normalizer
{
    /**
     * Banner styling per canonical reader verdict.
     *
     * Keys are exactly the contract's terminal states plus the two local
     * display states the server may render before a live check. Labels and
     * descriptions are NOT duplicated here: they come from ReaderVerdict, so a
     * change to reader copy cannot leave the report page saying something else.
     *
     * `trusted` is the only green banner. Painting `valid_untrusted` green was
     * the visual half of the contradiction this release removes, and an answer
     * that covered only a passage of the article is not green either.
     *
     * @var array<string,array{bg:string,color:string}>
     */
    public const VERDICT_STATES = [
        'trusted' => [
            'bg' => '#dcfce7',
            'color' => '#166534',
        ],
        'valid_untrusted' => [
            'bg' => '#fef3c7',
            'color' => '#92400e',
        ],
        'excerpt_verified' => [
            'bg' => '#f4f7fa',
            'color' => '#33475b',
        ],
        'excerpt_unconfirmed' => [
            'bg' => '#fff7ed',
            'color' => '#9a3412',
        ],
        'changed' => [
            'bg' => '#fee2e2',
            'color' => '#991b1b',
        ],
        'updated_unsigned' => [
            'bg' => '#f8fafc',
            'color' => '#475569',
        ],
        // A publisher withdrawing its own article shares the credential
        // caution palette, never the failure red of a rejected check.
        'retracted' => [
            'bg' => '#fdf6ec',
            'color' => '#7a4b0a',
        ],
        'unavailable' => [
            'bg' => '#f3f4f6',
            'color' => '#6b7280',
        ],
        'not_present' => [
            'bg' => '#f3f4f6',
            'color' => '#6b7280',
        ],
        'signed_unchecked' => [
            'bg' => '#e8eef6',
            'color' => '#1b2f50',
        ],
        'checking' => [
            'bg' => '#e8eef6',
            'color' => '#1b2f50',
        ],
    ];

    /** Assertion label families and exact rights versions this normalizer reads. */
    private const ACTION_LABELS = ['c2pa.actions'];
    private const INGREDIENT_LABELS = ['c2pa.ingredient'];
    private const TRAINING_LABELS = ['cawg.training-mining', 'c2pa.training-mining'];
    private const RIGHTS_LABELS = ['com.encypher.rights.v1', 'com.encypher.rights.v2'];
    private const CREATIVE_WORK_LABELS = ['stds.schema-org.CreativeWork'];

    /**
     * Normalize a provenance report into display sections.
     *
     * @param array $report Output of Rest::handle_provenance_request()->get_data().
     * @return array{scope:array,trust_verdict:array,signer_info:array,content_summary:array,rights_permissions:array,provenance_chain:array,checks:array,signed_package:array,manifest_details:array,technical_json:string}
     */
    public static function normalize(array $report): array
    {
        $post = isset($report['post']) && is_array($report['post']) ? $report['post'] : [];
        $c2pa = isset($report['c2pa']) && is_array($report['c2pa']) ? $report['c2pa'] : [];
        $verification = isset($report['verification']) && is_array($report['verification']) ? $report['verification'] : null;
        $metadata = ($verification && isset($verification['metadata']) && is_array($verification['metadata']))
            ? $verification['metadata']
            : [];
        $rights_projection = ($verification && isset($verification['rights']) && is_array($verification['rights']))
            ? $verification['rights']
            : [];
        $editorial = isset($report['editorial']) && is_array($report['editorial'])
            ? $report['editorial']
            : (($verification && isset($verification['editorial']) && is_array($verification['editorial']))
                ? $verification['editorial']
                : []);

        $verdict = self::resolve_verdict($verification, $report, $c2pa);
        $manifest = self::read_manifest($metadata);
        $validated = true !== ($verdict['fallback'] ?? false)
            && in_array($verdict['status'], ['trusted', 'valid_untrusted', 'excerpt_verified'], true);
        $record_present = ! empty($verdict['provenance_present'])
            || in_array($verdict['status'], ['trusted', 'valid_untrusted', 'excerpt_verified', 'excerpt_unconfirmed', 'changed', 'signed_unchecked'], true);

        return [
            'scope' => self::build_scope($editorial),
            'trust_verdict' => self::build_verdict($verdict),
            'signer_info' => self::build_signer($verdict, $verification, $metadata, $record_present),
            'content_summary' => self::build_summary($post, $c2pa, $validated ? $editorial : []),
            'rights_permissions' => $validated ? self::build_rights($manifest, $rights_projection) : self::empty_rights(),
            'provenance_chain' => $validated ? self::build_chain($post, $verdict, $verification, $manifest) : [],
            'checks' => self::build_checks($verdict),
            'signed_package' => $validated ? self::build_signed_package($editorial) : [],
            'manifest_details' => self::build_manifest_details($verdict, $verification, $metadata, $manifest, $c2pa, $validated, $record_present),
            'technical_json' => self::build_technical_json($report, $verification),
        ];
    }

    /**
     * Resolve the ONE verdict this page renders.
     *
     * A live `reader_verdict` wins. Absent one, the report falls back to the
     * same local pre-check the reader badge uses, so the two surfaces cannot
     * disagree: a post whose served bytes are not its committed signed snapshot
     * reads `changed`, an incomplete signing run reads `unavailable`, and
     * anything else reads `signed_unchecked`. None of those is a positive trust
     * claim, which is the point: trust requires a completed live check.
     *
     * @param array<string,mixed>|null $verification
     * @param array<string,mixed>      $report
     * @param array<string,mixed>      $c2pa
     * @return array<string,mixed>
     */
    private static function resolve_verdict(?array $verification, array $report, array $c2pa): array
    {
        foreach ([$verification, $report] as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }
            $read = ReaderVerdict::verdict_from_payload($candidate);
            if (null !== $read) {
                return $read;
            }
        }

        $status = isset($c2pa['status']) ? (string) $c2pa['status'] : '';
        $signed_statuses = ['c2pa_protected', 'c2pa_verified', 'signed', 'verified'];

        if (in_array($status, ['embedding_failed', 'media_signing_failed'], true)) {
            return ReaderVerdict::verdict_from_error('signing_incomplete');
        }
        if ('tampered' === $status) {
            return ReaderVerdict::verdict_from_error('provenance_not_current');
        }
        // A retraction this site recorded is its own answer, and it is not
        // an outage. Without this the report page fell through to
        // "could not check right now" for an article the publisher had
        // plainly withdrawn.
        if (ContentStatus::is_revoked($status)) {
            return self::local_verdict('retracted');
        }
        // Signed once, then edited here. The reader is told the publishing
        // order, not that a check rejected the article.
        if ('modified' === $status) {
            return ReaderVerdict::verdict_from_error('provenance_update_pending');
        }
        if (in_array($status, $signed_statuses, true)) {
            return self::local_verdict('signed_unchecked');
        }
        if ('not_signed' === $status || '' === $status) {
            return self::local_verdict('not_present');
        }

        return self::local_verdict('unavailable');
    }

    /**
     * A verdict record for a locally determined state, carrying no wire status
     * and no reason code so copy resolution uses the state's own sentence.
     *
     * @return array<string,mixed>
     */
    private static function local_verdict(string $state): array
    {
        return [
            'status' => $state,
            'wire_status' => '',
            'provenance_present' => false,
            'valid' => false,
            'tampered' => false,
            'revoked' => false,
            'reason_code' => '',
            'signer_trust' => 'unknown',
            'trust_policy' => '',
            'trust_anchor' => '',
            'trust_validation_time' => '',
            'retryable' => false,
        ];
    }

    /**
     * The banner: label, sentence, and colours, all keyed off the one verdict.
     *
     * @param array<string,mixed> $verdict
     * @return array{state:string,label:string,description:string,bg:string,color:string,trusted:bool,glyph:string,tone:string}
     */
    private static function build_verdict(array $verdict): array
    {
        $state = (string) $verdict['status'];
        $presentation = ReaderVerdict::presentation_for_verdict($verdict);
        $colours = self::VERDICT_STATES[$state] ?? self::VERDICT_STATES['unavailable'];

        return [
            'state' => $presentation['state'],
            'label' => $presentation['shortLabel'],
            'description' => ReaderVerdict::detail_copy($verdict),
            'bg' => $colours['bg'],
            'color' => $colours['color'],
            'trusted' => $presentation['trusted'],
            'glyph' => $presentation['glyph'],
            'tone' => $presentation['tone'],
        ];
    }

    /**
     * The named actor and claim signer, kept as independent facts.
     *
     * Accepting the claim signer's credential never promotes the named actor.
     * A named actor is "Verified identity" only when the verifier supplies an
     * explicit trusted CAWG identity result.
     *
     * @param array<string,mixed>      $verdict
     * @param array<string,mixed>|null $verification
     * @param array<string,mixed>      $metadata
     */
    private static function build_signer(
        array $verdict,
        ?array $verification,
        array $metadata,
        bool $record_present
    ): array {
        $identity = ReaderVerdict::localized_identity_table();
        $signer_trust = $record_present ? (string) $verdict['signer_trust'] : 'unknown';
        $trust = $identity['signerTrust'][$signer_trust] ?? $identity['signerTrust']['unknown'];
        $signer_name = null;
        if ($record_present && null !== $verification) {
            $name = $verification['signer_name'] ?? ($verification['signing_identity'] ?? null);
            $signer_name = is_string($name) && '' !== trim($name) ? self::plain_text(trim($name)) : null;
        }
        $actor = $record_present ? self::read_named_actor($verification) : self::empty_actor();

        return [
            'signer_name' => $signer_name,
            'name_label' => $trust['nameLabel'],
            'trust_label' => $trust['trustLabel'],
            'trust_value' => $trust['trustValue'],
            'trust_tone' => $trust['tone'],
            'signer_trust' => $signer_trust,
            'trust_list_member' => $record_present && 'trusted' === $signer_trust,
            'trust_anchor' => $record_present ? (string) $verdict['trust_anchor'] : '',
            'trust_policy' => $record_present ? (string) $verdict['trust_policy'] : '',
            'instance_id' => $record_present && ! empty($metadata['instance_id']) ? (string) $metadata['instance_id'] : null,
            'actor_name' => $actor['name'],
            'actor_name_label' => $actor['name_label'],
            'actor_trust_label' => $actor['trust_label'],
            'actor_trust_value' => $actor['trust_value'],
            'actor_trust_status' => $actor['trust_status'],
            'actor_verified' => $actor['verified'],
        ];
    }

    /** Build the content summary from non-identity post and signed facts. */
    private static function build_summary(array $post, array $c2pa, array $editorial): array
    {
        $scope = isset($editorial['scope']) && is_array($editorial['scope'])
            ? $editorial['scope']
            : [];
        $signed = 1 === (int) ($editorial['schema_version'] ?? 0)
            && 'article' === (string) ($scope['type'] ?? '')
            && isset($editorial['summary'])
            && is_array($editorial['summary'])
            ? $editorial['summary']
            : [];
        $headline = $signed['headlines'] ?? null;
        if (is_array($headline)) {
            $headline = $headline[0]['value'] ?? ($headline[0] ?? null);
        }
        $title = is_string($headline) && '' !== trim($headline)
            ? trim($headline)
            : (isset($post['title']) && '' !== trim((string) $post['title']) ? trim((string) $post['title']) : null);

        return [
            'title' => $title,
            'title_is_signed' => is_string($headline) && '' !== trim($headline),
            'published' => isset($post['published']) && '' !== $post['published'] ? self::format_date((string) $post['published']) : null,
            'modified' => isset($post['modified']) && '' !== $post['modified'] ? self::format_date((string) $post['modified']) : null,
            'url' => isset($post['url']) ? self::safe_http_url((string) $post['url']) : null,
            'total_sentences' => isset($c2pa['total_sentences']) ? (int) $c2pa['total_sentences'] : 0,
            // What the signature resolves to. Absent for articles signed
            // before the site recorded what the signer used.
            'carrier' => ProvenanceCarrier::is_stated((string) ($c2pa['carrier'] ?? ''))
                ? (string) $c2pa['carrier']
                : null,
        ];
    }
    /** @return array{name:?string,name_label:?string,trust_label:?string,trust_value:?string,trust_status:?string,verified:bool} */
    private static function empty_actor(): array
    {
        return [
            'name' => null,
            'name_label' => null,
            'trust_label' => null,
            'trust_value' => null,
            'trust_status' => null,
            'verified' => false,
        ];
    }

    /**
     * Read a CAWG named actor only when the verifier supplies explicit trust.
     *
     * Signer trust, a generic validation flag, and site settings cannot promote
     * an actor identity.
     */
    private static function read_named_actor(?array $verification): array
    {
        if (null === $verification) {
            return self::empty_actor();
        }
        $details = isset($verification['details']) && is_array($verification['details'])
            ? $verification['details']
            : [];
        $candidates = [];
        foreach ([$verification, $details] as $source) {
            if (isset($source['cawg_identities']) && is_array($source['cawg_identities'])) {
                foreach ($source['cawg_identities'] as $candidate) {
                    if (is_array($candidate)) {
                        $candidates[] = $candidate;
                    }
                }
            }
            if (isset($source['cawg_identity']) && is_array($source['cawg_identity'])) {
                $candidates[] = $source['cawg_identity'];
            }
        }
        $usable = [];
        foreach ($candidates as $candidate) {
            $name = is_string($candidate['named_actor'] ?? null) ? self::plain_text(trim($candidate['named_actor'])) : '';
            $status = is_string($candidate['trust_status'] ?? null) ? $candidate['trust_status'] : '';
            if ('' === $name || ! in_array($status, ['trusted', 'well_formed_untrusted', 'invalid'], true)) {
                continue;
            }
            $usable[] = ['name' => $name, 'status' => $status];
        }
        if ([] === $usable) {
            return self::empty_actor();
        }
        $selected = $usable[0];
        foreach ($usable as $candidate) {
            if ('trusted' === $candidate['status']) {
                $selected = $candidate;
                break;
            }
        }
        $identity = ReaderVerdict::localized_identity_table();
        $copy = 'trusted' === $selected['status']
            ? $identity['actorTrust']['trusted']
            : $identity['actorTrust']['untrusted'];

        return [
            'name' => $selected['name'],
            'name_label' => $copy['nameLabel'],
            'trust_label' => $copy['trustLabel'],
            'trust_value' => $copy['trustValue'],
            'trust_status' => $selected['status'],
            'verified' => 'trusted' === $selected['status'],
        ];
    }

    /** Exact check outcomes and the limit on what they establish. */
    private static function build_checks(array $verdict): array
    {
        $state = (string) ($verdict['status'] ?? 'unavailable');
        $signature = ! empty($verdict['valid'])
            ? __('Valid', 'encypher-provenance')
            : __('Not established', 'encypher-provenance');
        if ('invalid' === ($verdict['wire_status'] ?? '')) {
            $signature = __('Invalid', 'encypher-provenance');
        } elseif ('not_present' === $state) {
            $signature = __('No verification record', 'encypher-provenance');
        } elseif ('unavailable' === $state) {
            $signature = __('Not completed', 'encypher-provenance');
        }
        $content = true === ($verdict['fallback'] ?? false)
            ? __('Not established', 'encypher-provenance')
            : ('excerpt_verified' === $state
                ? __('The passage checked matches the signed article', 'encypher-provenance')
                : ('excerpt_unconfirmed' === $state
                    ? __('Wording not confirmed against the signed article', 'encypher-provenance')
                    : (! empty($verdict['valid'])
                        ? __('Matches the signed version', 'encypher-provenance')
                        : ('changed' === $state && ! in_array(($verdict['wire_status'] ?? ''), ['invalid', 'revoked'], true)
                            ? __('Does not match the signed version', 'encypher-provenance')
                            : __('Not established', 'encypher-provenance')))));
        $credential = 'trusted' === ($verdict['signer_trust'] ?? '')
            ? __('Accepted', 'encypher-provenance')
            : ('untrusted' === ($verdict['signer_trust'] ?? '')
                ? __('Not accepted', 'encypher-provenance')
                : __('Not established', 'encypher-provenance'));

        return [
            __('Signature', 'encypher-provenance') => $signature,
            __('Content match', 'encypher-provenance') => $content,
            __('Credential result', 'encypher-provenance') => $credential,
            'limitation' => ReaderVerdict::detail_copy($verdict),
        ];
    }

    /** Scope is context, not a positive verification claim. */
    private static function build_scope(array $editorial): array
    {
        $scope = 1 === (int) ($editorial['schema_version'] ?? 0)
            && isset($editorial['scope']) && is_array($editorial['scope'])
            ? $editorial['scope'] : [];
        return [
            'type' => in_array(($scope['type'] ?? ''), ['article', 'block'], true) ? $scope['type'] : 'article',
            'name' => is_string($scope['name'] ?? null) ? trim($scope['name']) : '',
        ];
    }

    /**
     * Project the committed editorial package only. Mutable post fields never
     * enter this historical section.
     */
    private static function build_signed_package(array $editorial): array
    {
        if (1 !== (int) ($editorial['schema_version'] ?? 0)) {
            return [];
        }
        $summary = isset($editorial['summary']) && is_array($editorial['summary'])
            ? $editorial['summary']
            : [];
        $technical = isset($editorial['technical']) && is_array($editorial['technical'])
            ? $editorial['technical']
            : [];
        $sections = isset($editorial['sections']) && is_array($editorial['sections'])
            ? array_values(array_filter($editorial['sections'], 'is_array'))
            : [];
        $json = '';
        if (isset($technical['ninjs']) && is_array($technical['ninjs'])) {
            $encoded = function_exists('wp_json_encode')
                ? wp_json_encode(self::redact_secrets($technical['ninjs']), JSON_PRETTY_PRINT)
                : json_encode(self::redact_secrets($technical['ninjs']), JSON_PRETTY_PRINT); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone test fallback; supported WordPress runtimes always provide wp_json_encode().
            $json = is_string($encoded) ? $encoded : '';
        }

        return [
            'scope' => self::build_scope($editorial),
            'summary' => $summary,
            'sections' => $sections,
            'technical_json' => $json,
        ];
    }

    /**
     * Read the facts a publisher recognizes out of the manifest's assertions.
     *
     * Only exact known labels and keys are read. An assertion shape this build
     * does not recognize is skipped rather than guessed at: a missing row is
     * correct, an invented one is not.
     *
     * @param array<string,mixed> $metadata verification.metadata
     * @return array{actions:list<string>,source_type:string,software_agent:string,ingredients:list<array{title:string,relationship:string}>,training:array<string,bool|string>,license_type:string,usage_terms:string,license_url:string,copyright_holder:string,contact_email:string,rights_resolution_url:string}
     */
    private static function read_manifest(array $metadata): array
    {
        $manifest = [
            'actions' => [],
            'source_type' => '',
            'software_agent' => '',
            'ingredients' => [],
            'training' => [],
            'license_type' => '',
            'usage_terms' => '',
            'license_url' => '',
            'copyright_holder' => '',
            'contact_email' => '',
            'rights_resolution_url' => '',
        ];

        $assertions = isset($metadata['assertions']) && is_array($metadata['assertions']) ? $metadata['assertions'] : [];
        foreach ($assertions as $assertion) {
            if (! is_array($assertion)) {
                continue;
            }
            $label = (string) ($assertion['label'] ?? '');
            $data = isset($assertion['data']) && is_array($assertion['data']) ? $assertion['data'] : [];

            if (self::label_matches($label, self::ACTION_LABELS)) {
                self::read_actions($data, $manifest);
                continue;
            }
            if (self::label_matches($label, self::INGREDIENT_LABELS)) {
                $title = self::plain_text(trim((string) ($data['title'] ?? '')));
                if ('' !== $title) {
                    $manifest['ingredients'][] = [
                        'title' => $title,
                        'relationship' => self::plain_text(trim((string) ($data['relationship'] ?? ''))),
                    ];
                }
                continue;
            }
            if (self::label_matches($label, self::TRAINING_LABELS)) {
                $use = isset($data['use']) && is_array($data['use']) ? $data['use'] : $data;
                foreach (['ai_training', 'ai_inference', 'data_mining'] as $key) {
                    if (array_key_exists($key, $use)) {
                        $manifest['training'][$key] = $use[$key];
                    }
                }
                continue;
            }
            if (in_array($label, self::RIGHTS_LABELS, true)) {
                $rights_data = isset($data['default_rights']) && is_array($data['default_rights'])
                    ? $data['default_rights']
                    : $data;
                $display = isset($rights_data['display']) && is_array($rights_data['display'])
                    ? $rights_data['display']
                    : [];
                $manifest['license_type'] = self::first_string(
                    $manifest['license_type'],
                    $rights_data['license_type'] ?? '',
                    $display['license_type'] ?? ''
                );
                $manifest['usage_terms'] = self::first_string(
                    $manifest['usage_terms'],
                    $display['usage_terms'] ?? '',
                    $rights_data['usage_terms'] ?? ''
                );
                $manifest['license_url'] = self::first_string(
                    $manifest['license_url'],
                    $display['license_url'] ?? '',
                    $rights_data['license_url'] ?? ''
                );
                $holder = $display['copyright_holder']
                    ?? ($rights_data['copyright_holder'] ?? '');
                $manifest['copyright_holder'] = self::first_string(
                    $manifest['copyright_holder'],
                    is_array($holder) ? ($holder['name'] ?? '') : $holder
                );
                $manifest['contact_email'] = self::first_string(
                    $manifest['contact_email'],
                    $display['contact_email'] ?? '',
                    $rights_data['contact_email'] ?? '',
                    $data['contact_email'] ?? ''
                );
                $manifest['rights_resolution_url'] = self::first_string(
                    $manifest['rights_resolution_url'],
                    $rights_data['rights_resolution_url'] ?? '',
                    $data['rights_resolution_url'] ?? ''
                );
                continue;
            }
            if (self::label_matches($label, self::CREATIVE_WORK_LABELS)) {
                $manifest['license_type'] = self::first_string($manifest['license_type'], $data['license'] ?? '', $data['license_type'] ?? '');
                $manifest['usage_terms'] = self::first_string($manifest['usage_terms'], $data['usageTerms'] ?? '', $data['usage_terms'] ?? '');
                $manifest['license_url'] = self::first_string($manifest['license_url'], $data['licenseUrl'] ?? '', $data['license_url'] ?? '');
                $manifest['copyright_holder'] = self::first_string(
                    $manifest['copyright_holder'],
                    is_array($data['copyrightHolder'] ?? null) ? ($data['copyrightHolder']['name'] ?? '') : ($data['copyrightHolder'] ?? ''),
                    $data['copyright_holder'] ?? ''
                );
            }
        }

        $manifest['ingredients'] = array_values($manifest['ingredients']);
        $manifest['actions'] = array_values(array_unique($manifest['actions']));

        return $manifest;
    }

    /**
     * @param array<string,mixed> $data     One actions assertion's data block.
     * @param array<string,mixed> $manifest Accumulator, by reference.
     */
    private static function read_actions(array $data, array &$manifest): void
    {
        $actions = isset($data['actions']) && is_array($data['actions']) ? $data['actions'] : [];
        foreach ($actions as $action) {
            if (! is_array($action)) {
                continue;
            }
            $name = trim((string) ($action['action'] ?? ''));
            if ('' !== $name) {
                $manifest['actions'][] = self::plain_action($name);
            }
            if ('' === $manifest['source_type'] && ! empty($action['digitalSourceType'])) {
                $manifest['source_type'] = self::plain_source_type((string) $action['digitalSourceType']);
            }
            if ('' === $manifest['software_agent'] && isset($action['softwareAgent'])) {
                $agent = $action['softwareAgent'];
                if (is_array($agent)) {
                    $version = trim((string) ($agent['version'] ?? ''));
                    $manifest['software_agent'] = trim((string) ($agent['name'] ?? '') . ('' !== $version ? ' ' . $version : ''));
                } elseif (is_string($agent)) {
                    $manifest['software_agent'] = $agent;
                }
            }
        }
    }

    /** Whether an assertion label belongs to one of the known families. */
    private static function label_matches(string $label, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (0 === strpos($label, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop the invisible characters that let a manifest value rewrite the
     * reading order of the labels around it.
     *
     * Escaping stops a value becoming markup; it does nothing about a right-to-
     * left override that makes `invoice<U+202E>gnp.exe` read as `invoiceexe.png`
     * on a rights row. These characters carry no display meaning in a name, a
     * licence or a title, so they are removed rather than escaped.
     */
    public static function plain_text(string $value): string
    {
        $stripped = preg_replace(
            '/[\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{2028}\x{2029}]/u',
            '',
            $value
        );

        return is_string($stripped) ? $stripped : $value;
    }

    /** The first non-empty candidate, keeping an already-resolved value. */
    private static function first_string(string $current, ...$candidates): string
    {
        if ('' !== $current) {
            return $current;
        }
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && '' !== trim($candidate)) {
                return self::plain_text(trim($candidate));
            }
        }

        return '';
    }

    /**
     * Plain-language name for a C2PA action. An unrecognized action is shown
     * verbatim: a real action name is more useful to a publisher than "Other".
     */
    private static function plain_action(string $action): string
    {
        $known = [
            'c2pa.created' => __('Created', 'encypher-provenance'),
            'c2pa.edited' => __('Edited', 'encypher-provenance'),
            'c2pa.published' => __('Published', 'encypher-provenance'),
            'c2pa.converted' => __('Format converted', 'encypher-provenance'),
            'c2pa.cropped' => __('Cropped', 'encypher-provenance'),
            'c2pa.resized' => __('Resized', 'encypher-provenance'),
            'c2pa.filtered' => __('Filtered', 'encypher-provenance'),
            'c2pa.placed' => __('Placed into this work', 'encypher-provenance'),
            'c2pa.opened' => __('Opened', 'encypher-provenance'),
            'c2pa.transcoded' => __('Transcoded', 'encypher-provenance'),
            'c2pa.repackaged' => __('Repackaged', 'encypher-provenance'),
        ];

        return $known[$action] ?? $action;
    }

    /** Plain-language digital source type; '' for a URI this build cannot name. */
    private static function plain_source_type(string $uri): string
    {
        $map = [
            'trainedAlgorithmicMedia' => __('Created with generative AI', 'encypher-provenance'),
            'compositeWithTrainedAlgorithmicMedia' => __('Includes generative AI', 'encypher-provenance'),
            'digitalCapture' => __('Captured by a camera or recording device', 'encypher-provenance'),
            'humanEdits' => __('Edited by a person', 'encypher-provenance'),
            'algorithmicMedia' => __('Generated by an algorithm', 'encypher-provenance'),
            'digitalArt' => __('Digital art', 'encypher-provenance'),
            'composite' => __('Composite of several sources', 'encypher-provenance'),
            'minorHumanEdits' => __('Lightly edited by a person', 'encypher-provenance'),
        ];
        foreach ($map as $suffix => $plain) {
            if (str_ends_with($uri, '/' . $suffix)) {
                return $plain;
            }
        }

        return '';
    }

    /** @return array<string,mixed> */
    private static function empty_rights(): array
    {
        return [
            'has_permissions' => false,
            'ai_training' => null,
            'ai_inference' => null,
            'data_mining' => null,
            'license_type' => null,
            'usage_terms' => null,
            'recorded_terms_url' => null,
            'recorded_rights_url' => null,
            'copyright_holder' => null,
            'license_required' => false,
            'inquiry_email' => null,
            'inquiry_contact_is_recorded' => false,
        ];
    }

    /**
     * Rights recorded in the validated signed version, plus a narrowly bounded
     * publisher contact for asking about permission available today.
     *
     * The unified verification rights block is authoritative when present.
     * Manifest assertions remain the fallback for older responses. Historical
     * license and resolution URLs stay evidence links; neither becomes a
     * current licensing offer. A contact address is actionable only when at
     * least one recorded permission explicitly requires a license.
     *
     * @param array<string,mixed> $manifest   Output of read_manifest().
     * @param array<string,mixed> $projection Public verification rights block.
     */
    private static function build_rights(array $manifest, array $projection): array
    {
        $embedded = isset($projection['embedded']) && is_array($projection['embedded'])
            ? $projection['embedded']
            : [];
        $embedded_rights = isset($embedded['rights']) && is_array($embedded['rights'])
            ? $embedded['rights']
            : [];
        $display = isset($embedded_rights['display']) && is_array($embedded_rights['display'])
            ? $embedded_rights['display']
            : [];
        $training_block = isset($embedded['training_mining']) && is_array($embedded['training_mining'])
            ? $embedded['training_mining']
            : [];
        $training = isset($training_block['use']) && is_array($training_block['use'])
            ? $training_block['use']
            : $manifest['training'];
        $permission = static function ($value) {
            if (is_bool($value)) {
                return $value;
            }
            if (
                is_string($value)
                && in_array($value, ['permitted', 'prohibited', 'license_required', 'unknown'], true)
            ) {
                return $value;
            }

            return 'unknown';
        };
        $license_type = self::first_string(
            '',
            $projection['license_type'] ?? '',
            $embedded_rights['license_type'] ?? '',
            $display['license_type'] ?? '',
            $manifest['license_type']
        );
        $usage_terms = self::first_string(
            '',
            $projection['usage_terms'] ?? '',
            $display['usage_terms'] ?? '',
            $embedded_rights['usage_terms'] ?? '',
            $manifest['usage_terms']
        );
        $license_url = self::first_string(
            '',
            $projection['license_url'] ?? '',
            $display['license_url'] ?? '',
            $embedded_rights['license_url'] ?? '',
            $manifest['license_url']
        );
        $resolution_url = self::first_string(
            '',
            $projection['resolution_url'] ?? '',
            $embedded_rights['rights_resolution_url'] ?? '',
            $manifest['rights_resolution_url']
        );
        $holder_value = $projection['copyright_holder']
            ?? ($display['copyright_holder'] ?? ($embedded_rights['copyright_holder'] ?? $manifest['copyright_holder']));
        $copyright_holder = is_array($holder_value)
            ? self::first_string('', $holder_value['name'] ?? '')
            : self::first_string('', $holder_value);

        $public_contact = self::safe_email(self::first_string(
            '',
            $projection['contact_email'] ?? ''
        ));
        $recorded_contact = self::safe_email(self::first_string(
            '',
            $display['contact_email'] ?? '',
            $embedded_rights['contact_email'] ?? '',
            $manifest['contact_email']
        ));
        $inquiry_email = $public_contact ?? $recorded_contact;

        $rights = [
            'has_permissions' => false,
            'ai_training' => array_key_exists('ai_training', $training) ? $permission($training['ai_training']) : null,
            'ai_inference' => array_key_exists('ai_inference', $training) ? $permission($training['ai_inference']) : null,
            'data_mining' => array_key_exists('data_mining', $training) ? $permission($training['data_mining']) : null,
            'license_type' => '' !== $license_type ? $license_type : null,
            'usage_terms' => '' !== $usage_terms ? $usage_terms : null,
            'recorded_terms_url' => '' !== $license_url ? self::safe_http_url($license_url) : null,
            'recorded_rights_url' => '' !== $resolution_url ? self::safe_http_url($resolution_url) : null,
            'copyright_holder' => '' !== $copyright_holder ? $copyright_holder : null,
            'license_required' => false,
            'inquiry_email' => null,
            'inquiry_contact_is_recorded' => false,
        ];
        $rights['license_required'] = in_array(
            'license_required',
            [$rights['ai_training'], $rights['ai_inference'], $rights['data_mining']],
            true
        );
        if ($rights['license_required'] && null !== $inquiry_email) {
            $rights['inquiry_email'] = $inquiry_email;
            $rights['inquiry_contact_is_recorded'] = null === $public_contact;
        }

        foreach (['ai_training', 'ai_inference', 'data_mining', 'license_type', 'usage_terms', 'recorded_terms_url', 'recorded_rights_url', 'copyright_holder'] as $key) {
            if (null !== $rights[$key]) {
                $rights['has_permissions'] = true;
                break;
            }
        }

        return $rights;
    }

    /**
     * The provenance chain: this work, plus the ingredients it was built from.
     *
     * Reached only for a verdict whose manifest validated; see normalize().
     *
     * @param array<string,mixed>      $post
     * @param array<string,mixed>      $verdict
     * @param array<string,mixed>|null $verification
     * @param array<string,mixed>      $manifest
     */
    private static function build_chain(array $post, array $verdict, ?array $verification, array $manifest): array
    {
        $actions = $manifest['actions'];

        $chain = [[
            'type' => 'current',
            'title' => isset($post['title']) && '' !== $post['title']
                ? (string) $post['title']
                : __('This content', 'encypher-provenance'),
            'signer' => '',
            'action' => ! empty($actions)
                ? implode(', ', $actions)
                : __('Signed', 'encypher-provenance'),
        ]];

        foreach ($manifest['ingredients'] as $ingredient) {
            $chain[] = [
                'type' => 'ingredient',
                'title' => $ingredient['title'],
                'signer' => '',
                'action' => '' !== $ingredient['relationship']
                    ? $ingredient['relationship']
                    : __('Ingredient', 'encypher-provenance'),
            ];
        }

        return $chain;
    }

    /**
     * Reader-readable manifest details.
     *
     * The rows answer concrete questions about a signed work: the asserted
     * claim signer, when it was signed, what was done to it, what it was built
     * from, where it came from, and how the verifier classified the credential.
     * Usage rights remain in their own primary section. Technical identifiers
     * and the sanitized verifier payload remain in the explicit technical
     * disclosure.
     *
     * Rows resolve to '' are dropped: an empty row invites the reader to
     * conclude the fact is absent from the manifest when it may simply be
     * something this build does not read.
     *
     * @param array<string,mixed>      $verdict
     * @param array<string,mixed>|null $verification
     * @param array<string,mixed>      $metadata
     * @param array<string,mixed>      $manifest
     * @param array<string,mixed>      $c2pa
     * @param bool                     $validated Whether the manifest validated.
     * @return array<string,string>
     */
    private static function build_manifest_details(
        array $verdict,
        ?array $verification,
        array $metadata,
        array $manifest,
        array $c2pa,
        bool $validated,
        bool $record_present
    ): array {
        $rows = [];
        $add = static function (string $label, $value) use (&$rows): void {
            if (! is_scalar($value)) {
                return;
            }
            $value = trim((string) $value);
            if ('' !== $value) {
                $rows[$label] = $value;
            }
        };

        $identity = ReaderVerdict::localized_identity_table();
        if ($record_present) {
            $actor = self::read_named_actor($verification);
            if (null !== $actor['name']) {
                $add((string) $actor['name_label'], self::plain_text((string) $actor['name']));
                $add((string) $actor['trust_label'], $actor['trust_value']);
            }
            $trust = $identity['signerTrust'][(string) $verdict['signer_trust']] ?? $identity['signerTrust']['unknown'];
            $signer = null !== $verification
                ? (string) ($verification['signer_name'] ?? ($verification['signing_identity'] ?? ''))
                : '';
            $add($trust['nameLabel'], self::plain_text($signer));
            $add($trust['trustLabel'], $trust['trustValue']);
            $add($identity['anchorLabel'], (string) $verdict['trust_anchor']);
            $add($identity['policyLabel'], (string) $verdict['trust_policy']);
            $signed_at = null !== $verification && ! empty($verification['signed_at'])
                ? (string) $verification['signed_at']
                : (string) ($c2pa['last_signed'] ?? '');
            $add(__('Signed', 'encypher-provenance'), '' !== $signed_at ? self::format_date($signed_at) : '');
        }
        $checked_at = null !== $verification && ! empty($verification['verified_at'])
            ? (string) $verification['verified_at']
            : (string) ($c2pa['last_verified'] ?? '');
        $add(__('Check recorded', 'encypher-provenance'), '' !== $checked_at ? self::format_date($checked_at) : '');

        if ($validated) {
            $add(__('What was done', 'encypher-provenance'), implode(', ', $manifest['actions']));
            $add(__('Source type', 'encypher-provenance'), $manifest['source_type']);
            $add(__('Signing tool', 'encypher-provenance'), $manifest['software_agent']);
            $ingredient_titles = array_map(
                static function (array $ingredient): string {
                    return '' !== $ingredient['relationship']
                        ? $ingredient['title'] . ' (' . $ingredient['relationship'] . ')'
                        : $ingredient['title'];
                },
                $manifest['ingredients']
            );
            $add(__('Built from', 'encypher-provenance'), implode(', ', $ingredient_titles));
        }

        $add(__('Result explanation', 'encypher-provenance'), ReaderVerdict::detail_copy($verdict));
        $add($identity['reasonLabel'], (string) $verdict['reason_code']);
        if ($record_present) {
            $add(__('Manifest', 'encypher-provenance'), isset($metadata['manifest_url']) ? self::safe_http_url((string) $metadata['manifest_url']) : '');
        }

        return $rows;
    }

    /** The exact verifier response, recursively stripped of common secrets. */
    private static function build_technical_json(array $report, ?array $verification): string
    {
        $source = self::redact_secrets(null !== $verification ? $verification : $report);
        $json = function_exists('wp_json_encode')
            ? wp_json_encode($source, JSON_PRETTY_PRINT)
            : json_encode($source, JSON_PRETTY_PRINT); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback only when wp_json_encode is unavailable.

        return is_string($json) ? $json : '';
    }

    /** @param mixed $value @return mixed */
    private static function redact_secrets($value)
    {
        if (! is_array($value)) {
            return $value;
        }
        $secret_keys = ['api_key', 'access_token', 'refresh_token', 'authorization', 'password', 'private_key', 'secret', 'client_secret'];
        $clean = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), $secret_keys, true)) {
                $clean[$key] = '[redacted]';
                continue;
            }
            $clean[$key] = self::redact_secrets($item);
        }

        return $clean;
    }

    /** Accept only absolute HTTP(S) URLs without embedded credentials. */
    private static function safe_http_url(string $value): ?string
    {
        if (
            preg_match('/[\x00-\x1F\x7F]/', $value)
            || preg_match('/%0[ad]/i', $value)
        ) {
            return null;
        }
        $value = trim($value);
        $parts = '' !== $value
            ? (function_exists('wp_parse_url')
                ? wp_parse_url($value)
                : parse_url($value)) // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- standalone test fallback; supported WordPress runtimes always provide wp_parse_url().
            : false;
        if (
            ! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || ! in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || '' === (string) $parts['host']
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }

        return $value;
    }

    /** Accept one bounded mailbox only; no URI query or encoded headers. */
    private static function safe_email(string $value): ?string
    {
        if (
            preg_match('/[\x00-\x1F\x7F]/', $value)
            || preg_match('/%0[ad]/i', $value)
        ) {
            return null;
        }
        $value = trim($value);
        if ('' === $value || strlen($value) > 254 || false === filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $separator = strrpos($value, '@');
        if (false === $separator || $separator < 1 || $separator > 64) {
            return null;
        }
        $local = substr($value, 0, $separator);
        $domain = substr($value, $separator + 1);
        if (
            ! preg_match("/\A[A-Za-z0-9.!#$'*+\/=_`{|}~-]+\z/D", $local)
            || str_starts_with($local, '.')
            || str_ends_with($local, '.')
            || str_contains($local, '..')
        ) {
            return null;
        }
        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            return null;
        }
        foreach ($labels as $label) {
            if (! preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\z/D', $label)) {
                return null;
            }
        }

        return $value;
    }

    /** Preserve recorded precision and offset; a missing zone is not UTC. */
    public static function format_date(string $value): ?string
    {
        $value = trim($value);
        if (
            ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?)?\z/', $value, $parts)
            || ! checkdate((int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0), (int) ($parts[1] ?? 0))
            || (isset($parts[4]) && (int) $parts[4] > 23)
            || (isset($parts[5]) && (int) $parts[5] > 59)
            || (isset($parts[6]) && (int) $parts[6] > 59)
        ) {
            return null;
        }
        try {
            $parsed = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable $exception) {
            return null;
        }
        $format = isset($parts[4])
            ? (isset($parts[6]) && '' !== $parts[6] ? 'M j, Y g:i:s A' : 'M j, Y g:i A')
            : 'M j, Y';
        if (! empty($parts[7])) {
            $format .= ' P';
        }
        return function_exists('wp_date')
            ? wp_date($format, $parsed->getTimestamp(), $parsed->getTimezone())
            : $parsed->format($format);
    }

    /**
     * Discoverability metadata for the report page <head>.
     *
     * Only a `trusted` verdict is indexable. Its structured data describes this
     * report page and the exact checks it records. It does not turn an asserted
     * signer into an author or publisher and makes no authenticity or content
     * trust judgement. Every other state and every error page stays noindex.
     *
     * Pure (no WP I/O) for testability.
     *
     * @param array $sections Output of normalize().
     * @param bool  $is_error Whether the underlying report was a WP_Error.
     * @return array{indexable:bool,title:string,description:string,jsonld:?array}
     */
    public static function seo_metadata(array $sections, bool $is_error): array
    {
        $verdict = isset($sections['trust_verdict']) && is_array($sections['trust_verdict']) ? $sections['trust_verdict'] : [];
        $summary = isset($sections['content_summary']) && is_array($sections['content_summary']) ? $sections['content_summary'] : [];
        $signer = isset($sections['signer_info']) && is_array($sections['signer_info']) ? $sections['signer_info'] : [];
        $package = isset($sections['signed_package']) && is_array($sections['signed_package']) ? $sections['signed_package'] : [];
        $scope = isset($package['scope']) && is_array($package['scope']) ? $package['scope'] : [];
        $is_section = 'block' === (string) ($scope['type'] ?? '');
        $section_name = trim((string) ($scope['name'] ?? ''));

        $state = $verdict['state'] ?? 'unavailable';
        $indexable = ! $is_error && ReaderVerdict::is_success_state((string) $state);

        $title = $is_section
            ? __('About this section - Encypher', 'encypher-provenance')
            : __('About this article - Encypher', 'encypher-provenance');
        if ($is_section && '' !== $section_name) {
            $title = sprintf(
                /* translators: %s: section name. */
                __('About section "%s" - Encypher', 'encypher-provenance'),
                $section_name
            );
        }
        $description = __('A report describing the signature, match with the signed version, and signing credential checks.', 'encypher-provenance');
        $jsonld = null;

        if ($indexable) {
            $content_title = isset($summary['title']) ? trim((string) $summary['title']) : '';
            if (! $is_section && '' !== $content_title) {
                $title = sprintf(
                    /* translators: %s: article title. */
                    __('About this article: "%s" - Encypher', 'encypher-provenance'),
                    $content_title
                );
            }
            $description = __('The report records a valid signature, a match between current content and the signed version, and verifier acceptance of the signing credential.', 'encypher-provenance');
            $jsonld = [
                '@context' => 'https://schema.org',
                '@type' => 'WebPage',
                'name' => $title,
                'description' => $description,
            ];
            if (! empty($signer['instance_id'])) {
                $jsonld['identifier'] = (string) $signer['instance_id'];
            }
        }

        return [
            'indexable' => $indexable,
            'title' => $title,
            'description' => $description,
            'jsonld' => $jsonld,
        ];
    }

    /**
     * How a URL read out of a manifest is shown to a reader.
     *
     * A licence or rights URL is a claim the signer wrote, and on the hash
     * signing path an unverified organization may write it. So the report shows
     * it as text with its domain named, and never as a link: a reader who
     * cannot click it cannot be sent to `javascript:`, `data:` or an attacker's
     * look-alike host by a value nobody vouched for.
     *
     * @param string $url Raw value from the manifest.
     * @return array{text:string,host:string} `host` is empty unless the value
     *         is an http/https URL with a host.
     */
    public static function display_url(string $url): array
    {
        $text = trim($url);
        if ('' === $text) {
            return ['text' => '', 'host' => ''];
        }

        $parts = function_exists('wp_parse_url') ? wp_parse_url($text) : parse_url($text); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback only when WP is not loaded.
        if (! is_array($parts)) {
            return ['text' => $text, 'host' => ''];
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? (string) $parts['host'] : '';
        if (('http' !== $scheme && 'https' !== $scheme) || '' === $host) {
            return ['text' => $text, 'host' => ''];
        }

        return ['text' => $text, 'host' => $host];
    }
}
