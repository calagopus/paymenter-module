<?php

namespace Paymenter\Extensions\Servers\Calagopus;

use App\Classes\Extension\Server;
use App\Events\Service\Updated as ServiceUpdated;
use App\Helpers\ExtensionHelper;
use App\Models\Server as ServerModel;
use App\Models\Service;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Paymenter\Extensions\Servers\Calagopus\Admin\Actions\SyncOAuthLinksAction;
use Paymenter\Extensions\Servers\Calagopus\Models\TrustedOauthClient;
use Paymenter\Extensions\Servers\Calagopus\Support\CalagopusAPI;
use Paymenter\Extensions\Servers\Calagopus\Support\CalagopusAPIException;
use Paymenter\Extensions\Servers\Calagopus\Support\OAuthSync;
use Paymenter\Extensions\Servers\Calagopus\Support\ServerSummary;

class Calagopus extends Server
{
    private ?CalagopusAPI $api = null;

    public function boot()
    {
        View::addNamespace('calagopus', __DIR__ . '/resources/views');
        Lang::addNamespace('calagopus', __DIR__ . '/lang');

        // Paymenter sets its own Passport client model after extensions boot, so swap ours in
        // once the app has finished booting. OAuth clients that redirect to a configured panel skip consent.
        app()->booted(fn () => Passport::useClientModel(TrustedOauthClient::class));

        // boot() runs once per extension name, so the listener walks every configured
        // Calagopus server itself instead of relying on this instance's config.
        User::deleting(function (User $user) {
            foreach (ServerModel::where('extension', 'Calagopus')->get() as $server) {
                $extension = ExtensionHelper::getExtension('server', $server->extension, $server->settings);

                $extension->deletePanelUser($user);
            }
        });

        Event::listen(ServiceUpdated::class, function (ServiceUpdated $event): void {
            $service = $event->service;

            if (!$service->wasChanged('label')) {
                return;
            }

            $server = $service->product?->server;
            if (!$server || strcasecmp($server->extension, 'Calagopus') !== 0) {
                return;
            }

            $config = ExtensionHelper::settingsToArray($server->settings);
            if (!filter_var($config['sync_service_label'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return;
            }

            try {
                (new self($config))->syncServerName($service);
            } catch (Exception $e) {
                // A panel outage must not prevent customers from renaming their Paymenter service.
                report($e);
            }
        });
    }

    /**
     * Delete the panel user linked to a Paymenter user, including every server they own.
     * Throws on API failure so the Paymenter deletion is aborted rather than leaving data behind.
     */
    public function deletePanelUser(User $user): void
    {
        if (!$this->boolSetting(['enabled' => $this->config('delete_users_on_delete')], 'enabled')) {
            return;
        }

        $panelUser = $this->api()->getUserByExternalId((string) $user->id);

        // Users created before external IDs were set may only be linked through OAuth
        $oauthProviderUuid = $this->config('oauth_provider_uuid');
        if (!$panelUser && $oauthProviderUuid) {
            $panelUser = $this->api()->getOAuthLinkedUser($oauthProviderUuid, (string) $user->id);
        }

        if (!$panelUser) {
            return;
        }

        foreach ($this->api()->getUserOwnedServers($panelUser['uuid']) as $server) {
            try {
                $this->api()->deleteServer($server['uuid'], force: true);
            } catch (CalagopusAPIException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
            }
        }

        $this->api()->deleteUser($panelUser['uuid']);
    }

    private function api(): CalagopusAPI
    {
        return $this->api ??= new CalagopusAPI($this->config('host'), $this->config('api_key'));
    }

    public function getConfig($values = []): array
    {
        return [
            [
                'name' => 'host',
                'label' => 'Panel URL',
                'type' => 'text',
                'description' => 'Full URL of your Calagopus panel (e.g. https://panel.example.com)',
                'required' => true,
                'validation' => 'url',
            ],
            [
                'name' => 'api_key',
                'label' => 'API Key',
                'type' => 'text',
                'description' => 'Admin API key for Calagopus',
                'required' => true,
                'encrypted' => true,
            ],
            [
                'name' => 'default_language',
                'label' => 'Default User Language',
                'type' => 'text',
                'description' => 'Default language for created users (e.g. "en").',
                'required' => false,
                'default' => 'en',
                'encrypted' => false,
                'validation' => 'alpha|size:2',
            ],
            [
                'name' => 'oauth_provider_uuid',
                'label' => 'OAuth Provider UUID',
                'type' => 'text',
                'description' => 'UUID of the Paymenter OAuth provider configured in Calagopus. Used to link users.',
                'required' => false,
                'encrypted' => false,
                'action' => SyncOAuthLinksAction::class,
            ],
            [
                'name' => 'delete_users_on_delete',
                'label' => 'Delete Panel Users With Paymenter Users',
                'type' => 'checkbox',
                'description' => 'When a user is deleted in Paymenter, also delete the linked panel user (matched by external ID) and every server they own on the panel.',
                'required' => false,
            ],
            [
                'name' => 'sync_service_label',
                'label' => 'Sync Paymenter Service Labels',
                'type' => 'checkbox',
                'description' => 'Rename the Calagopus server whenever its Paymenter service label is changed.',
                'default' => false,
            ],
        ];
    }

    public function testConfig(): bool|string
    {
        try {
            $this->api()->getLocations(perPage: 1);
        } catch (Exception $e) {
            return $e->getMessage();
        }

        return true;
    }

    public function getProductConfig($values = []): array
    {
        $nestList = [];
        try {
            foreach ($this->api()->getNests() as $nest) {
                $nestList[$nest['uuid']] = $nest['name'];
            }
        } catch (Exception $e) {
            // Ignore
        }

        $eggList = [];
        if (isset($values['nest_uuid']) && $values['nest_uuid'] !== '') {
            try {
                foreach ($this->api()->getEggs($values['nest_uuid']) as $egg) {
                    $eggList[$egg['uuid']] = $egg['name'];
                }
            } catch (Exception $e) {
                // Ignore
            }
        }

        $locationList = [];
        try {
            foreach ($this->api()->getLocations() as $loc) {
                $locationList[$loc['uuid']] = $loc['name'];
            }
        } catch (Exception $e) {
            // Ignore
        }

        $nodeList = ['' => '-- Auto (use locations) --'];
        try {
            foreach ($this->api()->getNodes() as $node) {
                $nodeList[$node['uuid']] = $node['name'] . ' (' . ($node['location']['name'] ?? 'N/A') . ')';
            }
        } catch (Exception $e) {
            // Ignore
        }

        $backupConfigList = ['' => '-- None (use node/location default) --'];
        try {
            foreach ($this->api()->getBackupConfigurations() as $backupConfig) {
                $backupConfigList[$backupConfig['uuid']] = $backupConfig['name'];
            }
        } catch (Exception $e) {
            // Ignore
        }

        return [
            [
                'name' => 'nest_uuid',
                'label' => 'Nest',
                'type' => 'select',
                'options' => $nestList,
                'required' => true,
                'live' => true,
            ],
            [
                'name' => 'egg_uuid',
                'label' => 'Egg',
                'type' => 'select',
                'options' => $eggList,
                'required' => true,
            ],
            [
                'name' => 'node_uuid',
                'label' => 'Node',
                'type' => 'select',
                'options' => $nodeList,
                'description' => 'Select a specific node, or leave as Auto to use location-based deploy.',
            ],
            [
                'name' => 'location_uuids',
                'label' => 'Location(s) (deploy mode)',
                'type' => 'select',
                'options' => $locationList,
                'multiple' => true,
                'database_type' => 'array',
                'description' => 'Used when no specific node is selected.',
                'required' => false,
            ],
            [
                'name' => 'memory',
                'label' => 'Memory',
                'type' => 'number',
                'suffix' => 'MiB',
                'required' => true,
                'min_value' => 0,
                'default' => 1024,
            ],
            [
                'name' => 'swap',
                'label' => 'Swap',
                'type' => 'number',
                'suffix' => 'MiB',
                'required' => true,
                'min_value' => -1,
                'default' => 0,
                'description' => 'Set to -1 for unlimited, 0 to disable.',
            ],
            [
                'name' => 'disk',
                'label' => 'Disk',
                'type' => 'number',
                'suffix' => 'MiB',
                'required' => true,
                'min_value' => 0,
                'default' => 10240,
            ],
            [
                'name' => 'cpu',
                'label' => 'CPU Limit',
                'type' => 'number',
                'suffix' => '%',
                'required' => true,
                'min_value' => 0,
                'default' => 100,
                'description' => '100 = 1 thread. Set to 0 for unlimited.',
            ],
            [
                'name' => 'memory_overhead',
                'label' => 'Memory Overhead',
                'type' => 'number',
                'suffix' => 'MiB',
                'required' => false,
                'min_value' => 0,
                'default' => 0,
                'description' => 'Hidden memory added to the container.',
            ],
            [
                'name' => 'io_weight',
                'label' => 'IO Weight',
                'type' => 'number',
                'required' => false,
                'min_value' => 10,
                'max_value' => 1000,
                'description' => 'Leave empty for default.',
            ],
            [
                'name' => 'allocations_limit',
                'label' => 'Allocations',
                'type' => 'number',
                'required' => true,
                'min_value' => 0,
                'default' => 1,
            ],
            [
                'name' => 'database_limit',
                'label' => 'Databases',
                'type' => 'number',
                'required' => true,
                'min_value' => 0,
                'default' => 0,
            ],
            [
                'name' => 'backup_limit',
                'label' => 'Backups',
                'type' => 'number',
                'required' => true,
                'min_value' => 0,
                'default' => 0,
            ],
            [
                'name' => 'schedule_limit',
                'label' => 'Schedules',
                'type' => 'number',
                'required' => true,
                'min_value' => 0,
                'default' => 0,
            ],
            [
                'name' => 'custom_feature_limits',
                'label' => 'Custom Feature Limits',
                'type' => 'text',
                'description' => 'Extension-added limits. Format: key:value,key:value (e.g. plugins:5,worlds:3). Individual limits can also be overridden via Paymenter config options using env_variable "feature_limit_<key>" (e.g. feature_limit_plugins).',
                'required' => false,
            ],
            [
                'name' => 'docker_image',
                'label' => 'Docker Image',
                'type' => 'text',
                'description' => 'Override the egg default. Leave blank for egg default.',
                'required' => false,
            ],
            [
                'name' => 'startup_command',
                'label' => 'Startup Command',
                'type' => 'text',
                'description' => 'Override the egg default startup. Leave blank for egg default.',
                'required' => false,
            ],
            [
                'name' => 'server_name_prefix',
                'label' => 'Server Name Prefix',
                'type' => 'text',
                'description' => 'E.g. "MC-" → "MC-12345". Blank defaults to "Server-".',
                'required' => false,
            ],
            [
                'name' => 'skip_installer',
                'label' => 'Skip Egg Install Script',
                'type' => 'checkbox',
                'description' => 'Skip the egg installation script if one is attached.',
            ],
            [
                'name' => 'start_on_completion',
                'label' => 'Start on Completion',
                'type' => 'checkbox',
                'description' => 'Start the server automatically after installation.',
            ],
            [
                'name' => 'hugepages_passthrough',
                'label' => 'Hugepages Passthrough',
                'type' => 'checkbox',
                'description' => 'Mount /dev/hugepages into the container.',
            ],
            [
                'name' => 'kvm_passthrough',
                'label' => 'KVM Passthrough',
                'type' => 'checkbox',
                'description' => 'Allow access to /dev/kvm inside the container.',
            ],
            [
                'name' => 'pinned_cpus',
                'label' => 'Pinned CPUs',
                'type' => 'text',
                'description' => 'Comma-separated CPU core IDs. E.g. "0,1,2". Leave blank for no pinning.',
                'required' => false,
            ],
            [
                'name' => 'backup_configuration_uuid',
                'label' => 'Backup Configuration',
                'type' => 'select',
                'options' => $backupConfigList,
                'description' => 'Optional backup configuration to assign, or leave as None to inherit from the node/location.',
                'required' => false,
            ],
        ];
    }

    private function parseCustomFeatureLimits(string $raw): array
    {
        $limits = [];
        $raw = trim($raw);
        if (empty($raw)) {
            return $limits;
        }

        foreach (explode(',', $raw) as $pair) {
            $pair = trim($pair);
            if (str_contains($pair, ':')) {
                [$key, $value] = explode(':', $pair, 2);
                $key = trim($key);
                $value = trim($value);
                if ($key !== '') {
                    $limits[$key] = $this->coerceFeatureLimitValue($value);
                }
            }
        }

        return $limits;
    }

    private function coerceFeatureLimitValue(mixed $value): int|bool|string
    {
        if (is_bool($value)) {
            return $value;
        }

        $str = trim((string) $value);
        if (is_numeric($str)) {
            return (int) $str;
        }

        $lower = strtolower($str);
        if ($lower === 'true' || $lower === 'false') {
            return filter_var($str, FILTER_VALIDATE_BOOLEAN);
        }

        return $str;
    }

    /**
     * Build the Calagopus feature_limits payload from product defaults, custom_feature_limits,
     * and any Paymenter config options prefixed with "feature_limit_<key>".
     */
    private function buildFeatureLimits(array $settings): array
    {
        $featureLimits = [
            'allocations' => (int) ($settings['allocations_limit'] ?? 1),
            'databases' => (int) ($settings['database_limit'] ?? 0),
            'backups' => (int) ($settings['backup_limit'] ?? 0),
            'schedules' => (int) ($settings['schedule_limit'] ?? 0),
        ];

        $customLimits = $this->parseCustomFeatureLimits((string) ($settings['custom_feature_limits'] ?? ''));
        $featureLimits = array_merge($featureLimits, $customLimits);

        foreach ($settings as $key => $value) {
            if (!is_string($key) || stripos($key, 'feature_limit_') !== 0) {
                continue;
            }

            $limitKey = strtolower(trim(substr($key, strlen('feature_limit_'))));
            if ($limitKey === '' || $value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }

            $featureLimits[$limitKey] = $this->coerceFeatureLimitValue($value);
        }

        return $featureLimits;
    }

    private function parsePinnedCpus(string $raw): array
    {
        $raw = trim($raw);
        if (empty($raw)) {
            return [];
        }

        return array_map('intval', array_filter(array_map('trim', explode(',', $raw)), 'is_numeric'));
    }

    /**
     * Read a setting/property using exact key match first and case-insensitive fallback second.
     * This lets Paymenter config options override egg variables as long as the key matches the egg env variable.
     */
    private function getSettingValue(array $settings, string $key, mixed &$value): bool
    {
        if (array_key_exists($key, $settings)) {
            $value = $settings[$key];

            return true;
        }

        foreach ($settings as $settingKey => $settingValue) {
            if (is_string($settingKey) && strcasecmp($settingKey, $key) === 0) {
                $value = $settingValue;

                return true;
            }
        }

        return false;
    }

    private function stringifySettingValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return implode(',', array_map(fn ($item) => (string) $item, $value));
        }

        return (string) ($value ?? '');
    }

    private function boolSetting(array $settings, string $key, bool $default = false): bool
    {
        $value = null;
        if (!$this->getSettingValue($settings, $key, $value)) {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value !== 0;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function buildEggVariablesPayload(array $eggVariables, array $settings): array
    {
        $variables = [];

        foreach ($eggVariables as $var) {
            $envKey = $var['env_variable'] ?? null;
            if (!$envKey) {
                continue;
            }

            $value = null;
            if (!$this->getSettingValue($settings, $envKey, $value)) {
                $value = $var['default_value'] ?? '';
            }

            $variables[] = [
                'env_variable' => $envKey,
                'value' => $this->stringifySettingValue($value),
            ];
        }

        return $variables;
    }

    /**
     * Config options only reach the egg when their environment variable matches an egg variable.
     * Renaming a variable on one side silently falls back to the egg default, so log the mismatch.
     */
    private function warnUnmatchedProperties(array $eggVariables, array $properties, Service $service): void
    {
        $eggKeys = array_map(
            fn ($var) => strtoupper((string) ($var['env_variable'] ?? '')),
            $eggVariables,
        );
        $reserved = ['SERVER_NAME', 'CUSTOM_SERVER_NAME'];

        $unmatched = array_filter(
            array_keys($properties),
            fn ($key) => is_string($key)
                && preg_match('/^[A-Z][A-Z0-9_]*$/', $key)
                && stripos($key, 'feature_limit_') !== 0
                && !in_array(strtoupper($key), $eggKeys, true)
                && !in_array(strtoupper($key), $reserved, true),
        );

        if (!empty($unmatched)) {
            Log::warning('Calagopus: config options for service #' . $service->id . ' do not match any egg variable and were ignored', [
                'unmatched' => array_values($unmatched),
                'egg_variables' => array_values(array_filter($eggKeys)),
            ]);
        }
    }

    private function sanitizeServerName(string $name): string
    {
        $name = trim($name);
        $name = preg_replace('/\s+/', ' ', $name);
        $name = preg_replace('/[^\pL\pN _\.\-]/u', '', $name);
        $name = trim($name);

        return Str::limit($name, 48, '');
    }

    private function buildServerName(array $settings, Service $service): string
    {
        $name = null;
        $hasName = $this->getSettingValue($settings, 'server_name', $name)
            || $this->getSettingValue($settings, 'custom_server_name', $name)
            || $this->getSettingValue($settings, 'SERVER_NAME', $name);

        if ($hasName) {
            $cleanName = $this->sanitizeServerName($this->stringifySettingValue($name));
            if ($cleanName !== '') {
                return $cleanName;
            }
        }

        $prefix = trim((string) ($settings['server_name_prefix'] ?? ''));

        return ($prefix ?: 'Server-') . $service->id;
    }

    /**
     * Rename the Calagopus server to match the service label shown in Paymenter.
     */
    public function syncServerName(Service $service): void
    {
        $name = $this->sanitizeServerName($service->label);
        if ($name === '') {
            return;
        }

        $server = $this->findServer($service->id, failIfNotFound: false);
        if (!$server || ($server['name'] ?? null) === $name) {
            return;
        }

        $this->api()->updateServer($server['uuid'], ['name' => $name]);
    }

    /**
     * Find a server by the service's external ID.
     */
    private function findServer(int $serviceId, bool $failIfNotFound = true): ?array
    {
        $server = $this->api()->getServerByExternalId((string) $serviceId);

        if (!$server && $failIfNotFound) {
            throw new Exception('Server not found on the panel.');
        }

        return $server;
    }

    /**
     * Generate a panel username for a Paymenter user, capped at the panel's 15 character limit.
     */
    private function generateUsername($orderUser): string
    {
        $baseName = preg_replace('/[^a-zA-Z0-9_]/', '', strtolower(Str::transliterate($orderUser->name ?? 'user')));
        if (strlen($baseName) < 3) {
            $baseName = 'user';
        }

        $idStr = (string) $orderUser->id;
        $maxNameLen = max(0, 14 - strlen($idStr));

        return substr($baseName, 0, $maxNameLen) . '_' . $idStr;
    }

    /**
     * Create the OAuth link for a panel user, if a provider is configured.
     * Failures are swallowed — a missing link is not worth failing provisioning over.
     */
    private function linkOAuthProvider(string $panelUserUuid, $orderUser): void
    {
        $oauthProviderUuid = $this->config('oauth_provider_uuid');

        if (!$oauthProviderUuid) {
            return;
        }

        try {
            $this->api()->createOAuthLink($panelUserUuid, $oauthProviderUuid, (string) $orderUser->id);
        } catch (Exception $e) {
            // Ignore
        }
    }

    /**
     * Find or create a Calagopus panel user for the given service user.
     * On 409 (email/username already exists) only links the existing user by email, and only if the customer's email is verified.
     */
    private function findOrCreateUser($orderUser): array
    {
        // Try lookup by oauth identifier if configured — already linked, nothing more to do
        $oauthProviderUuid = $this->config('oauth_provider_uuid');

        if ($oauthProviderUuid) {
            $linked = $this->api()->getOAuthLinkedUser($oauthProviderUuid, (string) $orderUser->id);
            if ($linked) {
                return $linked;
            }
        }

        $panelUser = $this->api()->findOrCreateUser(
            externalId: (string) $orderUser->id,
            email: $orderUser->email,
            firstName: $orderUser->first_name ?? $orderUser->name ?? 'User',
            lastName: $orderUser->last_name ?? '',
            username: $this->generateUsername($orderUser),
            language: $this->config('default_language') ?: 'en',
            emailVerified: $orderUser->hasVerifiedEmail(),
        );

        $this->linkOAuthProvider($panelUser['uuid'], $orderUser);

        return $panelUser;
    }

    /**
     * Link an existing Paymenter user to the configured OAuth provider on the panel.
     * Unlike findOrCreateUser this never provisions a panel account.
     *
     * @return string One of the OAuthSync::RESULT_* constants.
     */
    public function syncOAuthLink($orderUser): string
    {
        $oauthProviderUuid = $this->config('oauth_provider_uuid');

        if (!$oauthProviderUuid) {
            throw new Exception('No OAuth Provider UUID is configured for this server.');
        }

        if ($this->api()->getOAuthLinkedUser($oauthProviderUuid, (string) $orderUser->id)) {
            return OAuthSync::RESULT_ALREADY_LINKED;
        }

        $panelUser = $this->api()->getUserByExternalId((string) $orderUser->id);

        if (!$panelUser) {
            return OAuthSync::RESULT_NO_PANEL_USER;
        }

        if (strcasecmp($panelUser['email'] ?? '', $orderUser->email) !== 0) {
            return OAuthSync::RESULT_EMAIL_MISMATCH;
        }

        if (!$orderUser->hasVerifiedEmail()) {
            return OAuthSync::RESULT_EMAIL_UNVERIFIED;
        }

        $this->api()->createOAuthLink($panelUser['uuid'], $oauthProviderUuid, (string) $orderUser->id);

        return OAuthSync::RESULT_LINKED;
    }

    public function createServer(Service $service, $settings, $properties)
    {
        if ($this->findServer($service->id, failIfNotFound: false)) {
            throw new Exception('Server already exists on the panel.');
        }

        $settings = array_merge($settings, $properties);

        $panelUser = $this->findOrCreateUser($service->user);

        $nestUuid = $settings['nest_uuid'];
        $eggUuid = $settings['egg_uuid'];

        $egg = $this->api()->getEgg($nestUuid, $eggUuid);
        $eggVariables = $this->api()->getEggVariables($nestUuid, $eggUuid);

        $dockerImage = !empty($settings['docker_image'])
            ? $settings['docker_image']
            : (array_values($egg['docker_images'])[0] ?? '');
        $startup = !empty($settings['startup_command'])
            ? $settings['startup_command']
            : (isset($egg['startup']) ? $egg['startup'] : (isset($egg['startup_commands']['Default'])
                ? $egg['startup_commands']['Default']
                : (array_values($egg['startup_commands'])[0] ?? '')));

        $serverName = $this->buildServerName($settings, $service);
        $featureLimits = $this->buildFeatureLimits($settings);

        $variables = $this->buildEggVariablesPayload($eggVariables, $settings);
        $this->warnUnmatchedProperties($eggVariables, (array) $properties, $service);

        $ioWeight = isset($settings['io_weight']) && $settings['io_weight'] !== '' ? (int) $settings['io_weight'] : null;

        $serverPayload = [
            'owner_uuid' => $panelUser['uuid'],
            'egg_uuid' => $eggUuid,
            'start_on_completion' => $this->boolSetting($settings, 'start_on_completion'),
            'skip_installer' => $this->boolSetting($settings, 'skip_installer'),
            'external_id' => (string) $service->id,
            'name' => $serverName,
            'limits' => [
                'cpu' => (int) ($settings['cpu'] ?? 100),
                'memory' => (int) ($settings['memory'] ?? 1024),
                'memory_overhead' => (int) ($settings['memory_overhead'] ?? 0),
                'swap' => (int) ($settings['swap'] ?? 0),
                'disk' => (int) ($settings['disk'] ?? 10240),
            ],
            'pinned_cpus' => $this->parsePinnedCpus($settings['pinned_cpus'] ?? ''),
            'startup' => $startup,
            'image' => $dockerImage,
            'hugepages_passthrough_enabled' => $this->boolSetting($settings, 'hugepages_passthrough'),
            'kvm_passthrough_enabled' => $this->boolSetting($settings, 'kvm_passthrough'),
            'feature_limits' => $featureLimits,
            'variables' => $variables,
        ];

        if ($ioWeight !== null) {
            $serverPayload['limits']['io_weight'] = $ioWeight;
        }

        $backupConfigUuid = trim($settings['backup_configuration_uuid'] ?? '');
        if ($backupConfigUuid) {
            $serverPayload['backup_configuration_uuid'] = $backupConfigUuid;
        }

        $nodeUuid = $settings['node_uuid'] ?? '';

        if (!empty($nodeUuid)) {
            $allocations = $this->api()->getAvailableAllocations($nodeUuid);
            if (empty($allocations)) {
                throw new Exception('No available allocations on the selected node.');
            }

            $serverPayload['node_uuid'] = $nodeUuid;
            $serverPayload['allocation_uuid'] = $allocations[0]['uuid'];
            $serverPayload['allocation_uuids'] = [];

            $server = $this->api()->createServer($serverPayload);
        } else {
            // Auto-deploy with locations
            $locationUuids = $settings['location_uuids'] ?? [];
            if (is_string($locationUuids)) {
                $locationUuids = array_filter(array_map('trim', explode(',', $locationUuids)));
            }
            if (empty($locationUuids)) {
                throw new Exception('No node or location UUIDs configured for this product.');
            }

            $serverPayload['deployment'] = [
                'location_uuids' => array_values($locationUuids),
                'allow_overallocation' => false,
            ];

            $server = $this->api()->deployServer($serverPayload);
        }

        return [
            'server_uuid' => $server['uuid'],
            'link' => $this->api()->getServerUrl($server['uuid']),
        ];
    }

    public function suspendServer(Service $service, $settings, $properties)
    {
        $this->api()->suspendServer($this->findServer($service->id)['uuid']);

        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties)
    {
        $this->api()->unsuspendServer($this->findServer($service->id)['uuid']);

        return true;
    }

    public function terminateServer(Service $service, $settings, $properties)
    {
        $this->api()->deleteServer($this->findServer($service->id)['uuid']);

        return true;
    }

    public function upgradeServer(Service $service, $settings, $properties)
    {
        $server = $this->findServer($service->id);
        $settings = array_merge($settings, $properties);

        $featureLimits = $this->buildFeatureLimits($settings);

        $ioWeight = isset($settings['io_weight']) && $settings['io_weight'] !== '' ? (int) $settings['io_weight'] : null;

        $updateData = [
            'limits' => [
                'cpu' => (int) ($settings['cpu'] ?? 100),
                'memory' => (int) ($settings['memory'] ?? 1024),
                'memory_overhead' => (int) ($settings['memory_overhead'] ?? 0),
                'swap' => (int) ($settings['swap'] ?? 0),
                'disk' => (int) ($settings['disk'] ?? 10240),
            ],
            'feature_limits' => $featureLimits,
            'hugepages_passthrough_enabled' => $this->boolSetting($settings, 'hugepages_passthrough'),
            'kvm_passthrough_enabled' => $this->boolSetting($settings, 'kvm_passthrough'),
            'pinned_cpus' => $this->parsePinnedCpus($settings['pinned_cpus'] ?? ''),
        ];

        if ($ioWeight !== null) {
            $updateData['limits']['io_weight'] = $ioWeight;
        }

        $dockerImage = trim($settings['docker_image'] ?? '');
        if ($dockerImage) {
            $updateData['image'] = $dockerImage;
        }

        $backupConfigUuid = trim($settings['backup_configuration_uuid'] ?? '');
        $updateData['backup_configuration_uuid'] = $backupConfigUuid !== '' ? $backupConfigUuid : null;

        $this->api()->updateServer($server['uuid'], $updateData);

        return true;
    }

    public function getActions(Service $service)
    {
        $view = [
            'type' => 'view',
            'name' => 'server',
            'label' => __('calagopus::server.server'),
        ];

        try {
            $server = $this->findServer($service->id, failIfNotFound: false);
        } catch (Exception $e) {
            // The view explains the panel can't be reached instead of the service page silently losing it.
            return [$view];
        }

        if (!$server) {
            return [$view];
        }

        return [
            [
                'type' => 'button',
                'label' => __('calagopus::server.go_to_server'),
                'url' => $this->api()->getServerUrl($server['uuid']),
                'target' => '_blank',
            ],
            $view,
        ];
    }

    public function getView(Service $service, $settings, $properties, $view)
    {
        $summary = null;
        $error = false;

        try {
            $server = $this->findServer($service->id, failIfNotFound: false);
            if ($server) {
                $summary = ServerSummary::make($server, $this->getServerUsage($server));
            }
        } catch (Exception $e) {
            $error = true;
        }

        return view('calagopus::server', [
            'summary' => $summary,
            'error' => $error,
        ])->render();
    }

    /**
     * Live power state and usage of the server from Wings, or null if the node can't be reached.
     */
    private function getServerUsage(array $server): ?array
    {
        if (empty($server['node']['uuid']) || empty($server['uuid'])) {
            return null;
        }

        try {
            return $this->api()->getNodeServerResources($server['node']['uuid'])[$server['uuid']] ?? null;
        } catch (Exception $e) {
            return null;
        }
    }
}
