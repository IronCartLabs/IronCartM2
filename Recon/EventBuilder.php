<?php

/**
 * IronCart_Scan — builds the events of one Recon push.
 *
 * This is the only place that decides what leaves the store. docs/RECON.md
 * lists every field; keep the two in step.
 *
 * It collects data directly and does not run the scan checks, so the scan
 * execution paths pinned by ScanExecutionForkTest are not affected.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Recon;

use DateTimeImmutable;
use DateTimeZone;
use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Model\ModuleVersion;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Collects the inventory and turns it into signed-ready JSON bodies.
 */
class EventBuilder
{
    public const EVENT_MODULES = 'magento_recon.modules.reported';
    public const EVENT_HEALTH = 'magento_recon.health.reported';

    /**
     * Server limits (IronCartWeb `lib/magento-recon/module-ingest-handler.ts`).
     */
    public const MAX_MODULES = 1000;
    public const MAX_BASE_URLS = 50;
    public const MAX_BODY_BYTES = 1024 * 1024;

    /**
     * Adobe's own packages, left out first when the list is too long. Their
     * versions follow from the Magento version.
     */
    private const FIRST_PARTY_PATTERN = '#^magento/(module-|framework|theme-|language-)#';

    private const PATH_SECURE_BASE_URL = 'web/secure/base_url';
    private const PATH_UNSECURE_BASE_URL = 'web/unsecure/base_url';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly StorefrontStore $storefrontStore,
        private readonly ComposerLockReader $composerLockReader,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly ModuleVersion $moduleVersion
    ) {
    }

    /**
     * The events of one push, in sending order.
     *
     * @return array<string,string> Event type => JSON body.
     *
     * @throws PushException When the data cannot be sent as it is.
     */
    public function build(): array
    {
        $store = $this->store();

        return [
            self::EVENT_MODULES => $this->event(self::EVENT_MODULES, [
                'store' => $store + $this->magento(),
                'modules' => $this->modules(),
            ]),
            self::EVENT_HEALTH => $this->event(self::EVENT_HEALTH, [
                'store' => $store,
                'moduleVersion' => $this->moduleVersion->get(),
                'status' => 'ok',
            ]),
        ];
    }

    /**
     * The URLs the server matches against the store the key was issued for.
     * It checks every event, so both events carry both fields.
     *
     * `baseUrl` is the URL a scan upload sends as `store.base_url`: the
     * website registers a scanned store under it.
     *
     * No URL may be sent that only the admin uses. "Use Custom Admin URL"
     * saves it for store ID 0. A store can also keep it at default scope
     * and set the public URLs per website, and then a website without its
     * own URL inherits it. So the admin store's origin is left out of
     * `baseUrls`, unless the storefront is on the same origin.
     *
     * @return array{baseUrl:string,baseUrls:list<string>}
     */
    private function store(): array
    {
        $storeUrl = $this->storefrontUrl();
        $baseUrl = self::httpsUrl($storeUrl);
        if ($baseUrl === null) {
            throw new PushException(
                'The secure base URL (web/secure/base_url) of the default store view is not an https:// URL. '
                . 'Recon needs one to match this store. Nothing was sent.'
            );
        }

        $storeOrigin = self::httpsUrl($storeUrl, false);
        $adminOrigin = self::httpsUrl(
            $this->scopeConfig->getValue(
                self::PATH_SECURE_BASE_URL,
                ScopeInterface::SCOPE_STORE,
                Store::DEFAULT_STORE_ID
            ),
            false
        );

        $origins = [$storeOrigin => $storeOrigin];
        foreach ($this->storeManager->getWebsites() as $website) {
            $websiteId = (int) $website->getId();
            if ($websiteId === 0) {
                continue;
            }
            $origin = self::httpsUrl(
                $this->scopeConfig->getValue(
                    self::PATH_SECURE_BASE_URL,
                    ScopeInterface::SCOPE_WEBSITE,
                    $websiteId
                ),
                false
            );
            if ($origin !== null && $origin !== $adminOrigin) {
                $origins[$origin] = $origin;
            }
        }

        return [
            'baseUrl' => $baseUrl,
            'baseUrls' => array_slice(array_values($origins), 0, self::MAX_BASE_URLS),
        ];
    }

    /**
     * Same store and same fallback as UploadPayloadBuilder::resolveBaseUrl().
     */
    private function storefrontUrl(): mixed
    {
        $storeId = $this->storefrontStore->get()->getId();

        return $this->scopeConfig->getValue(self::PATH_SECURE_BASE_URL, ScopeInterface::SCOPE_STORE, $storeId)
            ?: $this->scopeConfig->getValue(self::PATH_UNSECURE_BASE_URL, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * @return array{magentoVersion:string,magentoEdition:string}
     */
    private function magento(): array
    {
        return [
            'magentoVersion' => (string) $this->productMetadata->getVersion(),
            'magentoEdition' => match (strtolower((string) $this->productMetadata->getEdition())) {
                'community' => 'oss',
                'enterprise', 'b2b' => 'commerce',
                default => 'unknown',
            },
        ];
    }

    /**
     * One entry per Composer package: name and version, nothing else from
     * the lockfile. Do not use ComposerLockReader's dist data here, and do
     * not add dist or source URLs: they can hold repository credentials.
     *
     * @return list<array{name:string,version:string,enabled:bool,composerPackage:string,source:string}>
     */
    private function modules(): array
    {
        try {
            $packages = $this->composerLockReader->packages();
        } catch (Throwable) {
            throw new PushException('composer.lock is missing or unreadable. Nothing was sent.');
        }
        if ($packages === []) {
            throw new PushException('composer.lock lists no packages. Nothing was sent.');
        }

        if (count($packages) > self::MAX_MODULES) {
            $packages = array_filter(
                $packages,
                static fn ($name): bool => preg_match(self::FIRST_PARTY_PATTERN, (string) $name) !== 1,
                ARRAY_FILTER_USE_KEY
            );
        }
        if (count($packages) > self::MAX_MODULES) {
            throw new PushException(sprintf(
                'composer.lock lists %d packages besides Magento\'s own modules. Recon accepts at most %d. '
                . 'Nothing was sent.',
                count($packages),
                self::MAX_MODULES
            ));
        }

        $modules = [];
        foreach ($packages as $name => $version) {
            $modules[] = [
                'name' => (string) $name,
                'version' => $version,
                'enabled' => true,
                'composerPackage' => (string) $name,
                'source' => 'composer',
            ];
        }

        return $modules;
    }

    /**
     * @param array<string,mixed> $fields
     */
    private function event(string $type, array $fields): string
    {
        $body = json_encode(
            [
                'eventType' => $type,
                'eventId' => bin2hex(random_bytes(16)),
                'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            ] + $fields,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );
        if (strlen($body) >= self::MAX_BODY_BYTES) {
            throw new PushException(sprintf(
                'The %s event is %d bytes. Recon accepts less than %d. Nothing was sent.',
                $type,
                strlen($body),
                self::MAX_BODY_BYTES
            ));
        }

        return $body;
    }

    /**
     * Lower-case scheme and host, no trailing slash; user info, query and
     * fragment are dropped. Null unless it is an absolute https:// URL.
     * Without the path it is an origin, so the default port goes too.
     *
     * @param mixed $url
     */
    private static function httpsUrl(mixed $url, bool $withPath = true): ?string
    {
        $parts = is_string($url) ? parse_url(trim($url)) : false;
        if (!is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') === ''
        ) {
            return null;
        }

        return 'https://' . strtolower($parts['host'])
            . (isset($parts['port']) && ($withPath || $parts['port'] !== 443) ? ':' . $parts['port'] : '')
            . ($withPath ? rtrim($parts['path'] ?? '', '/') : '');
    }
}
