<?php

/**
 * IronCart_Scan — upload orchestrator.
 *
 * Sits between `bin/magento ironcart:scan --upload` and the hardened HTTP
 * client. Owns the policy decisions the CLI command MUST get right every
 * time: opt-in gate, token check, payload-size guard, the no-PII
 * invariant ({@see UploadPiiGuard}), response-handling rules.
 *
 * The CLI command is a thin shell that delegates to this class so the
 * unit tests can exercise the policy directly without spinning up a
 * Symfony Console application.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Upload;

use IronCart\Scan\Model\ModuleVersion;
use Throwable;

/**
 * Orchestrates the `--upload` flow.
 */
class UploadRunner
{
    public function __construct(
        private readonly UploadConfig $config,
        private readonly UploadPayloadBuilder $payloadBuilder,
        private readonly UploadClient $client,
        private readonly ModuleVersion $installedVersion
    ) {
    }

    /**
     * Execute the upload flow.
     *
     * @param list<array{
     *     id:string,
     *     title:string,
     *     severity:string,
     *     evidence:mixed,
     *     remediation_url:string
     * }> $findings Admin usernames in their evidence, and values derived from
     *              them, are never uploaded: the payload builder removes them
     *              and this runner refuses a payload that still carries one.
     *              There is no opt-in.
     */
    public function run(array $findings): UploadRunnerOutcome
    {
        // Gate 1 — opt-in default OFF. Never opens a socket.
        if (!$this->config->isEnabled()) {
            return new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_OK,
                'Upload disabled (admin → Stores → Configuration → Ironcart → Scan Upload → Enable). Skipping.',
                '',
                null,
                null,
                true
            );
        }

        // Gate 2 — token must be set. Misconfiguration → non-zero so
        // cron picks it up; never opens a socket.
        $token = $this->config->token();
        if ($token === '') {
            return new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_MISCONFIGURED,
                '',
                'Upload enabled but no token configured. Nothing was uploaded. Uploading needs a Recon '
                . 'subscription. Ironcart issues upload tokens to subscribers on request: '
                . 'https://ironcart.dev/contact . Paste the token at '
                . 'Stores → Configuration → Ironcart → Scan Upload → Token.'
            );
        }

        // Build payload. Module-side size guards short-circuit before
        // any socket work.
        try {
            $payload = $this->payloadBuilder->build($findings);
        } catch (PayloadTooLargeException $e) {
            return new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_MISCONFIGURED,
                '',
                $e->getMessage() . ' Payload would exceed server limit.'
            );
        } catch (Throwable $e) {
            return new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_TRANSPORT,
                '',
                'Unable to build upload payload: ' . $e->getMessage()
            );
        }

        // Hard invariant — no admin email, no admin username key and
        // nothing but counts and flags in an admin-audit finding,
        // anywhere in the payload tree. The builder has already applied
        // the guard to finding evidence; this is the defense-in-depth
        // check on the finished payload, in case a future refactor adds
        // a field that bypasses it. One guard owns the rules (#243).
        if (!UploadPiiGuard::isClean($payload)) {
            return new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_MISCONFIGURED,
                '',
                'Refusing to upload: payload contains a forbidden PII key. '
                . 'This is a bug — please file at https://github.com/IronCartLabs/IronCartM2/issues.'
            );
        }

        // Send.
        $result = $this->client->post(
            $this->config->endpoint(),
            $payload,
            $token,
            'ironcart-magento-scan/' . $this->installedVersion->get(),
            $this->config->allowedHost()
        );

        if ($result->ok()) {
            $stdout = $result->viewUrl !== null
                ? sprintf('Scan uploaded: %s', $result->viewUrl)
                : 'Scan uploaded (server returned no view_url).';
            return new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_OK,
                $stdout,
                '',
                $result->viewUrl
            );
        }

        return $this->categoryToOutcome($result);
    }

    /**
     * Render the "quota exceeded" message. Public so the cron
     * job ({@see \IronCart\Scan\Cron\UploadScan}) can render the same
     * canonical message into `var/log/ironcart_scan.log` without copy-
     * pasting the wording.
     */
    public static function formatQuotaExceededMessage(?string $upgradeUrl): string
    {
        $base = 'Upload failed: upgrade required. The upload limit on ironcart.dev is reached, and '
            . 'more uploads need a Recon subscription.';
        if ($upgradeUrl !== null && $upgradeUrl !== '') {
            return $base . ' Upgrade at: ' . $upgradeUrl;
        }
        return $base . ' Upgrade at: https://ironcart.dev/pricing.';
    }

    /**
     * Map a non-OK client result to a runner outcome with operator-
     * friendly stderr. The response body is NEVER quoted — only the
     * stable category label.
     */
    private function categoryToOutcome(UploadClientResult $result): UploadRunnerOutcome
    {
        return match ($result->category) {
            UploadClientResult::CATEGORY_HOST_REJECTED => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_MISCONFIGURED,
                '',
                'Upload endpoint host does not match the configured allow-list. '
                . 'Check Stores → Configuration → Ironcart → Scan Upload → Endpoint.'
            ),
            UploadClientResult::CATEGORY_TIMEOUT => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_TRANSPORT,
                '',
                'Upload timed out after retry. Network or server-side congestion; try again later.'
            ),
            UploadClientResult::CATEGORY_TRANSPORT => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_TRANSPORT,
                '',
                'Upload transport failure (DNS, TLS, or libcurl error). Check outbound HTTPS connectivity.'
            ),
            UploadClientResult::CATEGORY_AUTH => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_MISCONFIGURED,
                '',
                'Upload rejected: invalid or expired token. Recon subscribers can ask Ironcart for a new '
                . 'one: https://ironcart.dev/contact'
            ),
            UploadClientResult::CATEGORY_QUOTA_EXCEEDED => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_QUOTA_EXCEEDED,
                '',
                self::formatQuotaExceededMessage($result->upgradeUrl),
                null,
                $result->upgradeUrl
            ),
            UploadClientResult::CATEGORY_PAYLOAD_TOO_LARGE => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_MISCONFIGURED,
                '',
                'Upload rejected: server reported payload too large. '
                . 'Trim the scan output or open an issue at https://github.com/IronCartLabs/IronCartM2/issues.'
            ),
            UploadClientResult::CATEGORY_BAD_REQUEST => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_SERVER,
                '',
                'Upload rejected: server reports the payload shape is invalid (bad_request). '
                . 'Update the IronCart_Scan module to the latest version.'
            ),
            UploadClientResult::CATEGORY_SERVER => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_SERVER,
                '',
                'Upload failed: server error after retry. Try again later or check status.ironcart.dev.'
            ),
            default => new UploadRunnerOutcome(
                UploadRunnerOutcome::EXIT_SERVER,
                '',
                'Upload failed: unexpected server response.'
            ),
        };
    }
}
