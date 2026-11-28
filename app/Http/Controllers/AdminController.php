<?php

declare(strict_types=1);

namespace Indieinabox\Http\Controllers;

use Indieinabox\BackgroundWorker\BackgroundWorker;
use Indieinabox\Core\Container;
use Indieinabox\Core\Database;
use Indieinabox\Localization\LocaleManager;
use Indieinabox\Repositories\Contracts\SettingsRepositoryInterface;
use Indieinabox\Services\ConfigurationService;
use Indieinabox\Services\ExportService;
use Indieinabox\Services\ImportService;
use Indieinabox\Services\MicrosubService;
use Indieinabox\Services\ModerationService;
use Indieinabox\Services\UpdateService;
use Indieinabox\Site\Site;
use Indieinabox\SiteBuilder\SiteBuilder;
use Indieinabox\Views\Admin\ConfigView;
use Indieinabox\Views\Admin\MicropubClientView;
use Indieinabox\Views\Admin\MicrosubReaderView;
use Indieinabox\Views\Admin\ModerationView;
use PDO;

/**
 * Controller managing administrative panels (settings, config, client, reader, moderation, cron).
 */
class AdminController extends AbstractController
{
    private ConfigurationService $configService;
    private ModerationService $moderationService;
    private ?MicrosubService $microsubService = null;
    private ?PDO $db;
    private ?SettingsRepositoryInterface $settingsRepo;

    public function __construct(
        Site $site,
        ?ConfigurationService $configService = null,
        ?ModerationService $moderationService = null,
        ?MicrosubService $microsubService = null,
        ?PDO $db = null,
        ?SettingsRepositoryInterface $settingsRepo = null,
    ) {
        parent::__construct($site);
        if ($db !== null) {
            $this->db = $db;
        } else {
            try {
                $this->db = Container::getInstance()->has(PDO::class)
                    ? Container::getInstance()->get(PDO::class)
                    : (class_exists(Database::class) ? Database::getDb() : null);
            } catch (\Throwable) {
                $this->db = null;
            }
        }

        if ($settingsRepo !== null) {
            $this->settingsRepo = $settingsRepo;
        } else {
            try {
                $this->settingsRepo = Container::getInstance()->has(SettingsRepositoryInterface::class)
                    ? Container::getInstance()->get(SettingsRepositoryInterface::class)
                    : (class_exists(Database::class) ? Database::getSettingsRepository() : null);
            } catch (\Throwable) {
                $this->settingsRepo = null;
            }
        }

        $this->configService = $configService ?? new ConfigurationService($this->settingsRepo);
        $this->moderationService = $moderationService ?? new ModerationService();
        $this->microsubService = $microsubService;
    }

    public function getConfigurationService(): ConfigurationService
    {
        return $this->configService;
    }

    public function getModerationService(): ModerationService
    {
        return $this->moderationService;
    }

    public function getMicrosubService(): MicrosubService
    {
        if ($this->microsubService === null) {
            $this->microsubService = new MicrosubService($this->db, null, $this->site);
        }
        return $this->microsubService;
    }

    public function index(): void
    {
        $this->redirect('/admin/microsub');
    }

    /**
     * Admin site configuration endpoint.
     */
    public function config(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params(43200);
            session_start();
        }

        $hasPassword = !empty($this->site->metadata->indieauthPassword);

        if (!$hasPassword) {
            $this->handleBootstrap();
            return;
        }

        if (isset($_GET['action']) && $_GET['action'] === 'logout') {
            $_SESSION = [];
            if (ini_get("session.use_cookies")) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params["path"],
                    $params["domain"],
                    $params["secure"],
                    $params["httponly"],
                );
            }
            session_destroy();
            $this->redirect('/admin/config');
            return;
        }

        if (isset($_GET['code']) && isset($_GET['state'])) {
            $this->handleCallback();
            return;
        }

        if (empty($_SESSION['admin_authenticated'])) {
            $this->redirectToAuth();
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (isset($_POST['action'])) {
                if ($_POST['action'] === 'bsky_test') {
                    header('Content-Type: application/json');
                    $handle = trim((string) ($_POST['atproto_handle'] ?? Database::getSetting('atproto_handle') ?? ''));
                    $password = trim((string) ($_POST['atproto_app_password'] ?? Database::getSetting('atproto_app_password') ?? ''));
                    $pds = trim((string) ($_POST['atproto_pds_url'] ?? Database::getSetting('atproto_pds_url') ?? 'https://bsky.social'));
                    $service = new \Indieinabox\AtProto\BskySyndicationService($this->site);
                    $result = $service->testCredentials($handle, $password, $pds);
                    echo json_encode($result);
                    exit;
                }
                if ($_POST['action'] === 'generate_nostr_keys') {
                    header('Content-Type: application/json; charset=utf-8');
                    $pair = \Indieinabox\Nostr\NostrKey::generate();
                    echo json_encode($pair);
                    exit;
                }
                if ($_POST['action'] === 'manual_update' && !empty($_POST['download_url'])) {
                    UpdateService::downloadAndInstall((string) $_POST['download_url']);
                    $this->redirect('/admin/config?saved=1');
                    return;
                }
                if ($_POST['action'] === 'rollback_update' && !empty($_POST['backup_filename'])) {
                    UpdateService::rollback((string) $_POST['backup_filename']);
                    $this->redirect('/admin/config?saved=1');
                    return;
                }
                if ($_POST['action'] === 'rebuild_site') {
                    $this->rebuildSite();
                    $this->redirect('/admin/config?rebuilt=1');
                    return;
                }
                if ($_POST['action'] === 'export_download') {
                    $exportService = new ExportService($this->site);
                    $exportDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iiab_web_exports';
                    if (!is_dir($exportDir)) {
                        @mkdir($exportDir, 0755, true);
                    }
                    $exportFile = $exportDir . DIRECTORY_SEPARATOR . 'indieinabox_export_' . date('Y-m-d_His') . '.tar.gz';
                    $skipContent = !empty($_POST['backup_skip_content']);
                    $skipMedia = !empty($_POST['backup_skip_media']);

                    $result = $exportService->export($exportFile, [
                        'skip_content' => $skipContent,
                        'skip_media' => $skipMedia,
                    ]);

                    if ($result['success'] && is_file($result['path'])) {
                        header('Content-Description: File Transfer');
                        header('Content-Type: application/gzip');
                        header('Content-Disposition: attachment; filename="' . basename($result['path']) . '"');
                        header('Expires: 0');
                        header('Cache-Control: must-revalidate');
                        header('Pragma: public');
                        header('Content-Length: ' . (string) filesize($result['path']));
                        readfile($result['path']);
                        @unlink($result['path']);
                        exit;
                    }

                    $this->redirect('/admin/config?export_error=1#tab-backups');
                    return;
                }
                if ($_POST['action'] === 'import_upload') {
                    if (isset($_FILES['import_file']) && is_array($_FILES['import_file']) && (int) ($_FILES['import_file']['error'] ?? -1) === UPLOAD_ERR_OK) {
                        $tmpPath = (string) $_FILES['import_file']['tmp_name'];
                        if (is_uploaded_file($tmpPath) || is_file($tmpPath)) {
                            $importService = new ImportService($this->site);
                            try {
                                $importService->import($tmpPath, [
                                    'verify_checksums' => true,
                                    'safety_backup' => true,
                                    'rebuild_site' => true,
                                ]);
                                $this->redirect('/admin/config?imported=1#tab-backups');
                                return;
                            } catch (\Throwable $e) {
                                $_SESSION['import_error_message'] = $e->getMessage();
                                $this->redirect('/admin/config?import_error=1#tab-backups');
                                return;
                            }
                        }
                    }
                    $this->redirect('/admin/config?import_error=1#tab-backups');
                    return;
                }
            }
            $this->saveConfig();
            return;
        }

        $config = $this->settingsRepo ? $this->settingsRepo->all() : Database::getAllSettings();
        $config['kinds'] = $this->settingsRepo ? $this->settingsRepo->getKinds() : Database::getKinds();
        $config['translations'] = $this->settingsRepo ? $this->settingsRepo->getTranslations() : Database::getTranslations();
        $this->html(ConfigView::renderConfig($this->site, $config));
    }

    /**
     * Admin Micropub web posting client.
     */
    public function micropub(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params(43200);
            session_start();
        }

        if (empty($_SESSION['admin_authenticated'])) {
            $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
            $this->redirect($fqdn . '/admin/config');
            return;
        }

        $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
        $this->html(MicropubClientView::render($fqdn));
    }

    /**
     * Admin Microsub timeline reader.
     */
    public function microsub(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params(43200);
            session_start();
        }

        if (empty($_SESSION['admin_authenticated'])) {
            $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
            $this->redirect($fqdn . '/admin/config');
            return;
        }

        $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
        $this->html(MicrosubReaderView::render($fqdn));
    }

    /**
     * Admin interactions and comments moderation panel.
     */
    public function moderation(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params(43200);
            session_start();
        }

        if (empty($_SESSION['admin_authenticated'])) {
            $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
            $this->redirect($fqdn . '/admin/config');
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $action = (string) ($_POST['action'] ?? '');
            $id = (string) ($_POST['id'] ?? '');
            $type = (string) ($_POST['type'] ?? 'pending');

            if ($action === 'approve') {
                $this->moderationService->approveInteraction($id, $type);
            } elseif ($action === 'delete') {
                $this->moderationService->deleteInteraction($id, $type);
            } elseif ($action === 'add_block') {
                $domain = !empty($_POST['domain']) ? (string) $_POST['domain'] : null;
                $actorUrl = !empty($_POST['actor_url']) ? (string) $_POST['actor_url'] : null;
                $blockAction = !empty($_POST['block_action']) ? (string) $_POST['block_action'] : 'block';
                $reason = !empty($_POST['reason']) ? (string) $_POST['reason'] : '';
                $fedMod = new \Indieinabox\Moderation\ModerationService($this->db);
                $fedMod->addBlock($domain, $actorUrl, $blockAction, $reason);
            } elseif ($action === 'remove_block') {
                $blockId = (int) ($_POST['id'] ?? 0);
                $fedMod = new \Indieinabox\Moderation\ModerationService($this->db);
                $fedMod->removeBlock($blockId);
            }

            $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
            $this->redirect($fqdn . '/admin/moderation');
            return;
        }

        $repo = $this->moderationService->getRepository();
        $pending = $repo->listByStatus('pending');
        $spam = $repo->listByStatus('spam');

        foreach ($pending as &$p) {
            $p['id_filename'] = $p['id'];
        }
        foreach ($spam as &$s) {
            $s['id_filename'] = $s['id'];
        }

        $fedMod = new \Indieinabox\Moderation\ModerationService($this->db);
        $blocks = $fedMod->getBlocks();

        $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
        $this->html(ModerationView::render($pending, $spam, $fqdn, $blocks));
    }

    /**
     * Cron endpoint triggering background processing.
     */
    public function cron(): void
    {
        if (!$this->validateWebhookToken('cron_token', ['CRON_TOKEN', 'WEBHOOK_TOKEN'])) {
            return;
        }

        http_response_code(200);
        $worker = new BackgroundWorker($this->site);
        $worker->runAll();
        echo "OK";
    }

    /**
     * Webhook endpoint triggering static site rebuild.
     */
    public function build(): void
    {
        if (!$this->validateWebhookToken('build_token', ['BUILD_TOKEN', 'WEBHOOK_TOKEN'])) {
            return;
        }

        $isAsync = !empty($_GET['async']) || !empty($_POST['async']);
        if ($isAsync) {
            $db = $this->db ?? Database::getDb();
            $stmt = $db->query("SELECT 1 FROM inbox_queue WHERE type = 'build_site'");
            if (!$stmt->fetch()) {
                $insert = $db->prepare("INSERT INTO inbox_queue (type, payload_json, created_at) VALUES (?, ?, ?)");
                $insert->execute(['build_site', json_encode([]), time()]);
            }
            $this->json([
                'status' => 202,
                'message' => 'Site build queued successfully.',
            ], 202);
            return;
        }

        $start = (float) microtime(true);
        $this->rebuildSite();
        $duration = round(((float) microtime(true) - $start) * 1000.0, 2);

        $this->json([
            'status' => 200,
            'message' => 'Site rebuilt successfully.',
            'duration_ms' => $duration,
            'timestamp' => time(),
        ], 200);
    }

    /**
     * Validates incoming webhook token against configured tokens and environment variables.
     *
     * @param string $configKey Setting key name (e.g. 'cron_token' or 'build_token')
     * @param list<string> $envFallbacks List of environment variable names to check
     * @return bool True if authorized, false otherwise.
     */
    public function validateWebhookToken(string $configKey, array $envFallbacks = []): bool
    {
        $configuredToken = (string) ($this->site->config[$configKey] ?? '');
        if ($configuredToken === '') {
            $configuredToken = (string) ($this->settingsRepo
                ? $this->settingsRepo->get($configKey, '')
                : Database::getSetting($configKey, ''));
        }
        if ($configuredToken === '') {
            foreach ($envFallbacks as $envName) {
                $val = getenv($envName);
                if ($val !== false && $val !== '') {
                    $configuredToken = (string) $val;
                    break;
                }
            }
        }

        $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remoteAddr !== '') {
            $isLocal = in_array($remoteAddr, ['127.0.0.1', '::1', 'localhost'], true);
        } else {
            $isLocal = (PHP_SAPI === 'cli');
        }

        if ($configuredToken === '') {
            if ($isLocal) {
                return true;
            }
            $targetVar = $envFallbacks[0] ?? $configKey;
            $this->json([
                'status' => 403,
                'error' => 'Forbidden: Token is not configured. Set ' . $targetVar . ' in environment or settings.',
            ], 403);
            return false;
        }

        $providedToken = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
        if ($providedToken === '') {
            $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
            if (str_starts_with($auth, 'Bearer ')) {
                $providedToken = substr($auth, 7);
            }
        }
        if ($providedToken === '') {
            $providedToken = (string) (
                $_SERVER['HTTP_X_WEBHOOK_TOKEN']
                ?? $_SERVER['HTTP_X_CRON_TOKEN']
                ?? $_SERVER['HTTP_X_BUILD_TOKEN']
                ?? ''
            );
        }

        if ($providedToken === '' || !hash_equals($configuredToken, $providedToken)) {
            $this->json([
                'status' => 401,
                'error' => 'Unauthorized: Invalid or missing token.',
            ], 401);
            return false;
        }

        return true;
    }

    private function handleBootstrap(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $password = (string) ($_POST['indieauth_password'] ?? '');
            $sitename = (string) ($_POST['sitename'] ?? 'My Site Name');
            $fqdn = (string) ($_POST['fqdn'] ?? '');

            if ($password === '') {
                $this->html(ConfigView::renderBootstrap('Password cannot be empty.'));
                return;
            }

            $this->configService->bootstrap($password, $sitename, $fqdn);
            $this->rebuildSite();
            $this->redirect('/admin/microsub');
            return;
        }

        $this->html(ConfigView::renderBootstrap());
    }

    private function redirectToAuth(): void
    {
        $state = bin2hex(random_bytes(16));
        $_SESSION['auth_state'] = $state;

        $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
        $clientId = $fqdn . '/admin/config';
        $redirectUri = $fqdn . '/admin/config';

        $authUrl = $fqdn . '/auth'
            . '?client_id=' . urlencode($clientId)
            . '&redirect_uri=' . urlencode($redirectUri)
            . '&state=' . urlencode($state)
            . '&scope=config'
            . '&response_type=code';

        $this->redirect($authUrl);
    }

    private function handleCallback(): void
    {
        $state = (string) ($_GET['state'] ?? '');
        $code = (string) ($_GET['code'] ?? '');

        if (empty($_SESSION['auth_state']) || !hash_equals($_SESSION['auth_state'], $state)) {
            http_response_code(400);
            echo 'Invalid state parameter.';
            return;
        }

        $db = $this->db ?? Database::getDb();
        $codeHash = hash('sha256', $code);
        $stmt = $db->prepare('SELECT * FROM indieauth_codes WHERE code_hash = :hash');
        $stmt->bindValue(':hash', $codeHash);
        $stmt->execute();
        $codeData = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$codeData) {
            http_response_code(400);
            echo 'Invalid or expired authorization code.';
            return;
        }

        $stmtDel = $db->prepare('DELETE FROM indieauth_codes WHERE code_hash = :hash');
        $stmtDel->bindValue(':hash', $codeHash);
        $stmtDel->execute();

        if ($codeData['expires_at'] < time()) {
            http_response_code(400);
            echo 'Authorization code has expired.';
            return;
        }

        $expectedClientId = rtrim($this->site->metadata->fqdn ?? '', '/') . '/admin/config';
        if (rtrim($codeData['client_id'], '/') !== rtrim($expectedClientId, '/')) {
            http_response_code(400);
            echo 'Client ID mismatch.';
            return;
        }

        $_SESSION['admin_authenticated'] = true;
        unset($_SESSION['auth_state']);

        $redirectUrl = $_SESSION['redirect_after_login'] ?? '/admin/microsub';
        unset($_SESSION['redirect_after_login']);

        $this->redirect($redirectUrl);
    }

    protected function saveConfig(): void
    {
        $currentConfig = $this->settingsRepo ? $this->settingsRepo->all() : Database::getAllSettings();
        $currentConfig['kinds'] = $this->settingsRepo ? $this->settingsRepo->getKinds() : Database::getKinds();
        $currentConfig['translations'] = $this->settingsRepo ? $this->settingsRepo->getTranslations() : Database::getTranslations();
        $currentConfig['urltranslations'] = $this->settingsRepo ? $this->settingsRepo->getUrlTranslations() : Database::getUrlTranslations();

        $base = trim((string) ($_POST['base'] ?? ''), '/');
        $currentConfig['base'] = (strlen($base) > 0 && $base !== '/') ? ('/' . ltrim($base, '/')) : '/';
        $currentConfig['sitename'] = trim((string) ($_POST['sitename'] ?? 'My Site Name'));
        $currentConfig['fqdn'] = rtrim(trim((string) ($_POST['fqdn'] ?? '')), '/');
        $currentConfig['author'] = trim((string) ($_POST['author'] ?? ''));
        $currentConfig['contentdir'] = !empty($_POST['contentdir']) ? trim((string) $_POST['contentdir']) : 'content';
        $currentConfig['outputdir'] = !empty($_POST['outputdir']) ? trim((string) $_POST['outputdir']) : 'public';
        $currentConfig['defaultcategory'] = trim((string) ($_POST['defaultcategory'] ?? 'General'));
        $currentConfig['htmlpostprocessing'] = (string) ($_POST['htmlpostprocessing'] ?? 'minify');
        $currentConfig['translation_parity'] = (string) ($_POST['translation_parity'] ?? 'full');
        $currentConfig['translation_auto'] = (string) ($_POST['translation_auto'] ?? 'pseudo');
        $currentConfig['ai_translation_provider'] = trim((string) ($_POST['ai_translation_provider'] ?? ''));
        if (isset($_POST['ai_translation_api_key']) && trim((string) $_POST['ai_translation_api_key']) !== '') {
            $currentConfig['ai_translation_api_key'] = trim((string) $_POST['ai_translation_api_key']);
        }
        $currentConfig['ai_translation_model'] = trim((string) ($_POST['ai_translation_model'] ?? ''));
        $currentConfig['ai_translation_endpoint'] = trim((string) ($_POST['ai_translation_endpoint'] ?? ''));
        if (!empty($_POST['install_official_theme_slug'])) {
            $starterSlug = trim((string) $_POST['install_official_theme_slug']);
            $themesDir = (Database::$dataDir ? Database::$dataDir . DIRECTORY_SEPARATOR . 'themes' : 'themes');
            $res = \Indieinabox\Theme\ThemeStarterService::installOfficialTheme($starterSlug, $themesDir);
            if ($res['success']) {
                $currentConfig['active_theme'] = $starterSlug;
            }
        } elseif (isset($_POST['active_theme'])) {
            $currentConfig['active_theme'] = trim((string) $_POST['active_theme']);
        }

        if (isset($_FILES['custom_theme_zip']) && !empty($_FILES['custom_theme_zip']['tmp_name'])) {
            $themesDir = (Database::$dataDir ? Database::$dataDir . DIRECTORY_SEPARATOR . 'themes' : 'themes');
            try {
                $installedSlug = $this->configService->installTheme($_FILES['custom_theme_zip'], $themesDir);
                $currentConfig['active_theme'] = $installedSlug;
            } catch (\Throwable $e) {
                // Graceful fallback on invalid zip
            }
        }

        $currentConfig['buildall'] = isset($_POST['buildall']);
        $currentConfig['prettylinks'] = isset($_POST['prettylinks']);
        $currentConfig['activitypub_enabled'] = isset($_POST['activitypub_enabled']);
        $currentConfig['webmention_enabled'] = isset($_POST['webmention_enabled']);
        $currentConfig['webarchive_enabled'] = isset($_POST['webarchive_enabled']);
        $currentConfig['disable_shortlinks'] = isset($_POST['disable_shortlinks']);
        $currentConfig['download_media_image'] = isset($_POST['download_media_image']);
        $currentConfig['download_media_video'] = isset($_POST['download_media_video']);
        $currentConfig['download_media_audio'] = isset($_POST['download_media_audio']);
        $currentConfig['download_media_max_size_mb'] = isset($_POST['download_media_max_size_mb']) ? (float) $_POST['download_media_max_size_mb'] : 10.0;
        $currentConfig['skipstatic'] = isset($_POST['skipstatic']);
        $currentConfig['forcestaticoverride'] = isset($_POST['forcestaticoverride']);
        $currentConfig['auto_upgrade_stable'] = !empty($_POST['auto_upgrade_stable']);
        $currentConfig['auto_upgrade_nightly'] = !empty($_POST['auto_upgrade_nightly']);

        $currentConfig['backup_dir'] = trim((string) ($_POST['backup_dir'] ?? '../backup'));
        $currentConfig['backup_limit'] = isset($_POST['backup_limit']) ? max(1, (int) $_POST['backup_limit']) : 5;
        $currentConfig['backup_cron_enabled'] = isset($_POST['backup_cron_enabled']);
        $currentConfig['backup_skip_content'] = isset($_POST['backup_skip_content']);
        $currentConfig['backup_skip_media'] = isset($_POST['backup_skip_media']);

        $currentConfig['activitypub_handle'] = trim((string) ($_POST['activitypub_handle'] ?? 'schwartz'));
        $currentConfig['activitypub_cache_remote_emojis'] = isset($_POST['activitypub_cache_remote_emojis']);
        $currentConfig['feed_limit'] = isset($_POST['feed_limit']) ? (int) $_POST['feed_limit'] : 20;

        if (isset($_POST['atproto_handle'])) {
            $currentConfig['atproto_handle'] = trim((string) $_POST['atproto_handle']);
        }
        if (isset($_POST['atproto_app_password']) && trim((string) $_POST['atproto_app_password']) !== '') {
            $currentConfig['atproto_app_password'] = trim((string) $_POST['atproto_app_password']);
        }
        if (isset($_POST['atproto_pds_url'])) {
            $currentConfig['atproto_pds_url'] = trim((string) $_POST['atproto_pds_url']) ?: 'https://bsky.social';
        }
        if (isset($_POST['atproto_did'])) {
            $currentConfig['atproto_did'] = trim((string) $_POST['atproto_did']);
        }
        $currentConfig['atproto_auto_syndicate'] = isset($_POST['atproto_auto_syndicate']) ? '1' : '0';

        // Nostr configuration
        $currentConfig['nostr_enabled'] = isset($_POST['nostr_enabled']);
        $currentConfig['nostr_auto_syndicate'] = isset($_POST['nostr_auto_syndicate']);
        if (isset($_POST['nostr_nip05_name'])) {
            $currentConfig['nostr_nip05_name'] = trim((string) $_POST['nostr_nip05_name']);
        }
        if (isset($_POST['nostr_privkey'])) {
            $privInput = trim((string) $_POST['nostr_privkey']);
            if ($privInput !== '' && !str_starts_with($privInput, '••••')) {
                if (str_starts_with($privInput, 'nsec1')) {
                    $privHex = \Indieinabox\Nostr\NostrKey::nsecToHex($privInput);
                } else {
                    $privHex = strtolower($privInput);
                }
                $currentConfig['nostr_privkey'] = $privHex;
                if (empty($_POST['nostr_pubkey'])) {
                    $currentConfig['nostr_pubkey'] = \Indieinabox\Nostr\NostrKey::derivePublicKey($privHex);
                }
            }
        }
        if (isset($_POST['nostr_pubkey']) && !empty($_POST['nostr_pubkey'])) {
            $pubInput = trim((string) $_POST['nostr_pubkey']);
            if (str_starts_with($pubInput, 'npub1')) {
                $pubHex = \Indieinabox\Nostr\NostrKey::npubToHex($pubInput);
            } else {
                $pubHex = strtolower($pubInput);
            }
            $currentConfig['nostr_pubkey'] = $pubHex;
        }
        if (isset($_POST['nostr_relays']) && is_array($_POST['nostr_relays'])) {
            $relays = [];
            foreach ($_POST['nostr_relays'] as $r) {
                if (is_array($r) && !empty($r['url'])) {
                    $u = trim((string) $r['url']);
                    if ($u !== '' && $u !== 'wss://') {
                        $relays[] = [
                            'url' => $u,
                            'active' => !empty($r['active']),
                        ];
                    }
                }
            }
            if (!empty($relays)) {
                $currentConfig['nostr_relays'] = $relays;
            }
        }

        $currentConfig['cron_token'] = trim((string) ($_POST['cron_token'] ?? ''));
        $currentConfig['build_token'] = trim((string) ($_POST['build_token'] ?? ''));

        $supportVal = (string) ($_POST['support'] ?? 'md, txt, html, htm');
        $currentConfig['support'] = array_values(array_filter(array_map('trim', explode(',', $supportVal))));

        $langs = [];
        if (isset($_POST['lang'])) {
            if (is_array($_POST['lang'])) {
                $langs = array_values(array_filter(array_map('trim', $_POST['lang'])));
            } else {
                $langs = array_values(array_filter(array_map('trim', explode(',', (string) $_POST['lang']))));
            }
        }
        if (isset($_POST['remove_lang'])) {
            $removeLang = trim((string) $_POST['remove_lang']);
            if (count($langs) > 1) {
                $langs = array_values(array_filter($langs, fn($l) => $l !== $removeLang));
            }
        }
        if (isset($_POST['set_main_lang'])) {
            $setMain = trim((string) $_POST['set_main_lang']);
            if (in_array($setMain, $langs, true)) {
                $langs = array_values(array_unique(array_merge([$setMain], $langs)));
            }
        }
        if (isset($_POST['move_up_lang'])) {
            $target = trim((string) $_POST['move_up_lang']);
            $idx = array_search($target, $langs, true);
            if ($idx !== false && $idx > 0) {
                $prev = $langs[$idx - 1];
                $langs[$idx - 1] = $target;
                $langs[$idx] = $prev;
            }
        }
        if (isset($_POST['move_down_lang'])) {
            $target = trim((string) $_POST['move_down_lang']);
            $idx = array_search($target, $langs, true);
            if ($idx !== false && $idx < count($langs) - 1) {
                $next = $langs[$idx + 1];
                $langs[$idx + 1] = $target;
                $langs[$idx] = $next;
            }
        }
        if (empty($langs)) {
            $langs = ['en'];
        }

        $oldLangs = $currentConfig['lang'] ?? ['en'];
        if (!is_array($oldLangs)) {
            $oldLangs = [$oldLangs];
        }
        $addedLangs = array_diff($langs, $oldLangs);
        $defaultOldLang = $oldLangs[0] ?? 'en';

        $currentConfig['lang'] = $langs;
        $currentConfig['defaultlang'] = $langs[0];
        $validModes = ['native_short', 'native', 'native_long', 'code_short', 'short', 'code_long'];
        $currentConfig['lang_display_mode'] = in_array($_POST['lang_display_mode'] ?? '', $validModes, true) ? (string) $_POST['lang_display_mode'] : ($currentConfig['lang_display_mode'] ?? 'native_short');

        $twtxtNick = trim((string) ($_POST['twtxt_nick'] ?? ''));
        $twtxtDesc = trim((string) ($_POST['twtxt_description'] ?? ''));
        $twtxtAvatar = trim((string) ($_POST['twtxt_avatar'] ?? ''));
        $following = [];
        foreach (explode("\n", (string) ($_POST['twtxt_following'] ?? '')) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $line, 2);
            if (count($parts) === 2) {
                $following[] = ['nick' => $parts[0], 'url' => $parts[1]];
            }
        }
        $hubs = [];
        foreach (explode("\n", (string) ($_POST['twtxt_hubs'] ?? '')) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $hubs[] = $line;
            }
        }
        $currentConfig['twtxt'] = [
            'nick' => $twtxtNick,
            'description' => $twtxtDesc,
            'avatar' => $twtxtAvatar,
            'following' => $following,
            'hubs' => $hubs,
        ];

        if (isset($_POST['shortlink']) && is_array($_POST['shortlink'])) {
            $currentConfig['shortlink'] = [
                'enabled' => isset($_POST['shortlink']['enabled']),
                'server' => trim((string) ($_POST['shortlink']['server'] ?? '')),
                'parameter' => trim((string) ($_POST['shortlink']['parameter'] ?? 'shorten')),
                'auth_header' => trim((string) ($_POST['shortlink']['auth_header'] ?? '')),
                'auth_token' => trim((string) ($_POST['shortlink']['auth_token'] ?? '')),
            ];
        }

        $removeKind = isset($_POST['remove_kind']) ? trim((string) $_POST['remove_kind']) : null;
        if (isset($_POST['kinds']) && is_array($_POST['kinds'])) {
            $newKinds = [];
            foreach ($_POST['kinds'] as $k => $data) {
                if ($k === '__new__') {
                    if (empty($data['content_dir']) || empty($data['key'])) {
                        continue;
                    }
                    $k = trim((string) $data['key']);
                    if (empty($k)) {
                        continue;
                    }
                }
                if ($removeKind !== null && $k === $removeKind) {
                    continue;
                }

                $contentDirData = $data['content_dir'] ?? '';
                $cleanContentDir = [];
                if (is_array($contentDirData)) {
                    foreach ($contentDirData as $langCode => $dirName) {
                        $cleanContentDir[trim((string) $langCode)] = trim((string) $dirName);
                    }
                } else {
                    $cleanContentDir = trim((string) $contentDirData);
                }

                $newKinds[$k] = [
                    'content_dir' => $cleanContentDir,
                    'title' => $data['title'] ?? [],
                    'palette' => [
                        'bg' => trim((string) ($data['palette']['bg'] ?? '#ffffff')),
                        'fg' => trim((string) ($data['palette']['fg'] ?? '#000000')),
                    ],
                    'has_title' => isset($data['has_title']),
                    'show_on_home' => isset($data['show_on_home']),
                    'show_in_menu' => isset($data['show_in_menu']),
                    'display_mode' => trim((string) ($data['display_mode'] ?? 'default')),
                ];
            }

            if (empty($newKinds)) {
                $defaultKindTitle = [];
                $defaultContentDir = [];
                foreach ($langs as $l) {
                    $defaultKindTitle[$l] = 'Articles';
                    $defaultContentDir[$l] = 'articles';
                }
                $newKinds['article'] = [
                    'content_dir' => $defaultContentDir,
                    'title' => $defaultKindTitle,
                    'palette' => [
                        'bg' => '#ffffff',
                        'fg' => '#000000',
                    ],
                    'has_title' => true,
                    'show_on_home' => true,
                    'show_in_menu' => true,
                    'display_mode' => 'default',
                ];
            }
            $currentConfig['kinds'] = $newKinds;
        }

        if (empty($currentConfig['kinds'])) {
            $defaultKindTitle = [];
            $defaultContentDir = [];
            foreach ($langs as $l) {
                $defaultKindTitle[$l] = 'Articles';
                $defaultContentDir[$l] = 'articles';
            }
            $currentConfig['kinds'] = [
                'article' => [
                    'content_dir' => $defaultContentDir,
                    'title' => $defaultKindTitle,
                    'palette' => [
                        'bg' => '#ffffff',
                        'fg' => '#000000',
                    ],
                    'has_title' => true,
                    'show_on_home' => true,
                    'show_in_menu' => true,
                    'display_mode' => 'default',
                ],
            ];
        }

        if (isset($_POST['translations']) && is_array($_POST['translations'])) {
            $newTranslations = [];
            foreach ($_POST['translations'] as $origText => $langsData) {
                if (is_array($langsData)) {
                    foreach ($langsData as $langCode => $val) {
                        $newTranslations[trim((string) $origText)][trim((string) $langCode)] = trim((string) $val);
                    }
                }
            }
            $currentConfig['translations'] = $newTranslations;
        }

        if (isset($_POST['urltranslations']) && is_array($_POST['urltranslations'])) {
            $newUrlTranslations = [];
            foreach ($_POST['urltranslations'] as $origUrl => $langsData) {
                if (is_array($langsData)) {
                    foreach ($langsData as $langCode => $val) {
                        $newUrlTranslations[trim((string) $origUrl)][trim((string) $langCode)] = trim((string) $val);
                    }
                }
            }
            $currentConfig['urltranslations'] = $newUrlTranslations;
        }

        if (!empty($addedLangs)) {
            foreach ($addedLangs as $nl) {
                LocaleManager::applyLocale($currentConfig, $nl, false);
            }
        }

        if (isset($_POST['autofill_locale'])) {
            $targetLocale = trim((string) $_POST['autofill_locale']);
            $forceOverwrite = !empty($_POST['autofill_overwrite']);
            if ($targetLocale === 'all') {
                foreach ($currentConfig['lang'] as $l) {
                    LocaleManager::applyLocale($currentConfig, $l, $forceOverwrite);
                }
            } else {
                LocaleManager::applyLocale($currentConfig, $targetLocale, $forceOverwrite);
            }
        }

        if (!empty($addedLangs)) {
            if (!empty($currentConfig['translations'])) {
                foreach ($currentConfig['translations'] as $phraseKey => &$langVals) {
                    foreach ($addedLangs as $nl) {
                        if (!isset($langVals[$nl]) || $langVals[$nl] === '') {
                            $langVals[$nl] = $langVals[$defaultOldLang] ?? $phraseKey;
                        }
                    }
                }
                unset($langVals);
            }
            if (!empty($currentConfig['urltranslations'])) {
                foreach ($currentConfig['urltranslations'] as $urlKey => &$langVals) {
                    foreach ($addedLangs as $nl) {
                        if (!isset($langVals[$nl]) || $langVals[$nl] === '') {
                            $langVals[$nl] = $langVals[$defaultOldLang] ?? $urlKey;
                        }
                    }
                }
                unset($langVals);
            }
            if (!empty($currentConfig['kinds'])) {
                foreach ($currentConfig['kinds'] as $k => &$kindData) {
                    if (isset($kindData['title']) && is_array($kindData['title'])) {
                        foreach ($addedLangs as $nl) {
                            if (!isset($kindData['title'][$nl]) || $kindData['title'][$nl] === '') {
                                $kindData['title'][$nl] = $kindData['title'][$defaultOldLang] ?? ucfirst($k);
                            }
                        }
                    }
                    if (isset($kindData['content_dir'])) {
                        if (is_string($kindData['content_dir'])) {
                            $baseDir = $kindData['content_dir'];
                            $kindData['content_dir'] = [];
                            foreach ($currentConfig['lang'] as $l) {
                                $kindData['content_dir'][$l] = $baseDir;
                            }
                        }
                        if (is_array($kindData['content_dir'])) {
                            foreach ($addedLangs as $nl) {
                                if (!isset($kindData['content_dir'][$nl]) || $kindData['content_dir'][$nl] === '') {
                                    $kindData['content_dir'][$nl] = $kindData['content_dir'][$defaultOldLang] ?? $k;
                                }
                            }
                        }
                    }
                }
                unset($kindData);
            }
        }

        if (!empty($_POST['new_password'])) {
            $currentConfig['indieauth_password'] = password_hash((string) $_POST['new_password'], PASSWORD_BCRYPT);
        }

        $db = $this->db ?? Database::getDb();
        foreach ($currentConfig as $key => $val) {
            if ($key === 'kinds' || $key === 'translations' || $key === 'urltranslations') {
                continue;
            }
            $this->configService->saveSetting((string) $key, $val);
        }

        $db->exec('DELETE FROM kinds');
        if (isset($currentConfig['kinds']) && is_array($currentConfig['kinds'])) {
            $newKindspath = [];
            foreach ($currentConfig['kinds'] as $k => $v) {
                if (isset($v['content_dir']) && is_string($v['content_dir'])) {
                    $decoded = json_decode($v['content_dir'], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $v['content_dir'] = $decoded;
                    }
                }
                /** @psalm-suppress InvalidCast — $v may be non-array at runtime despite Psalm's inference */
                $valStr = is_array($v) ? (json_encode($v, JSON_UNESCAPED_UNICODE) ?: '') : (string) $v;
                $stmt = $db->prepare('INSERT INTO kinds (kind_key, config_json) VALUES (:k, :v)');
                $stmt->bindValue(':k', (string) $k);
                $stmt->bindValue(':v', $valStr);
                $stmt->execute();

                $cd = $v['content_dir'] ?? [];
                if (is_array($cd)) {
                    $newKindspath[$k] = array_values($cd);
                } else {
                    $newKindspath[$k] = [$cd];
                }
            }
            $stmt = $db->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (:key, :val)');
            $stmt->bindValue(':key', 'kindspath');
            $stmt->bindValue(':val', json_encode($newKindspath, JSON_UNESCAPED_UNICODE));
            $stmt->execute();
        }

        if (isset($currentConfig['translations']) && is_array($currentConfig['translations'])) {
            foreach ($currentConfig['translations'] as $phraseKey => $langsData) {
                if (is_array($langsData)) {
                    foreach ($langsData as $lang => $phraseValue) {
                        $stmt = $db->prepare('SELECT id FROM translations WHERE lang = :lang AND phrase_key = :key');
                        $stmt->bindValue(':lang', $lang);
                        $stmt->bindValue(':key', $phraseKey);
                        $stmt->execute();
                        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                        if ($row) {
                            $upd = $db->prepare('UPDATE translations SET phrase_value = :val WHERE id = :id');
                            $upd->bindValue(':val', $phraseValue);
                            $upd->bindValue(':id', $row['id']);
                            $upd->execute();
                        } else {
                            $ins = $db->prepare('INSERT INTO translations (lang, phrase_key, phrase_value) VALUES (:lang, :key, :val)');
                            $ins->bindValue(':lang', $lang);
                            $ins->bindValue(':key', $phraseKey);
                            $ins->bindValue(':val', $phraseValue);
                            $ins->execute();
                        }
                    }
                }
            }
        }

        if (isset($currentConfig['urltranslations']) && is_array($currentConfig['urltranslations'])) {
            foreach ($currentConfig['urltranslations'] as $urlKey => $langsData) {
                if (is_array($langsData)) {
                    foreach ($langsData as $lang => $urlValue) {
                        $stmt = $db->prepare('SELECT id FROM url_translations WHERE lang = :lang AND slug_key = :key');
                        $stmt->bindValue(':lang', $lang);
                        $stmt->bindValue(':key', $urlKey);
                        $stmt->execute();
                        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                        if ($row) {
                            $upd = $db->prepare('UPDATE url_translations SET slug_value = :val WHERE id = :id');
                            $upd->bindValue(':val', $urlValue);
                            $upd->bindValue(':id', $row['id']);
                            $upd->execute();
                        } else {
                            $ins = $db->prepare('INSERT INTO url_translations (lang, slug_key, slug_value) VALUES (:lang, :key, :val)');
                            $ins->bindValue(':lang', $lang);
                            $ins->bindValue(':key', $urlKey);
                            $ins->bindValue(':val', $urlValue);
                            $ins->execute();
                        }
                    }
                }
            }
        }

        $this->rebuildSite();
        $this->redirect('/admin/config?saved=1');
    }

    public function rebuildSite(): void
    {
        ob_start();
        $basePath = $this->site->paths->baseDir;
        $config = $this->settingsRepo ? $this->settingsRepo->all() : Database::getAllSettings();
        $config['kinds'] = $this->settingsRepo ? $this->settingsRepo->getKinds() : Database::getKinds();
        $config['translations'] = $this->settingsRepo ? $this->settingsRepo->getTranslations() : Database::getTranslations();
        $config['urltranslations'] = $this->settingsRepo ? $this->settingsRepo->getUrlTranslations() : Database::getUrlTranslations();

        $newSite = new Site();
        $newSite->paths->baseDir = $basePath;
        $newSite->config = $config;

        if (isset($config['sitename'])) {
            $newSite->metadata->sitename = (string) $config['sitename'];
        }
        if (isset($config['author'])) {
            $newSite->metadata->author = (string) $config['author'];
        }
        if (isset($config['fqdn'])) {
            $newSite->metadata->fqdn = (string) $config['fqdn'];
        }
        if (isset($config['indieauth_password'])) {
            $newSite->metadata->indieauthPassword = (string) $config['indieauth_password'];
        }
        if (isset($config['support']) && is_array($config['support'])) {
            $newSite->support->support = $config['support'];
        }
        if (isset($config['buildall'])) {
            $newSite->options->buildAll = (bool) $config['buildall'];
        }
        if (isset($config['outputdir'])) {
            $baseOut = (string) $config['outputdir'];
            $newSite->paths->outputDirHtml = $baseOut . '_html';
            $newSite->paths->outputDirGemini = $baseOut . '_gemini';
            $newSite->paths->outputDirGopher = $baseOut . '_gopher';
            $newSite->paths->outputDirMedia = $baseOut . '_media';
        }
        if (isset($config['contentdir'])) {
            $newSite->paths->contentDir = (string) $config['contentdir'];
        }
        if (isset($config['defaultcategory'])) {
            $newSite->support->defaultCategory = (string) $config['defaultcategory'];
        }
        if (isset($config['htmlpostprocessing'])) {
            $newSite->options->htmlpostprocessing = (string) $config['htmlpostprocessing'];
        }
        if (isset($config['prettylinks'])) {
            $newSite->options->prettylinks = (bool) $config['prettylinks'];
        }
        if (isset($config['feed_limit'])) {
            $newSite->options->feed_limit = (int) $config['feed_limit'];
        }
        if (isset($config['lang'])) {
            $newSite->localization->lang = is_array($config['lang']) ? $config['lang'] : [$config['lang']];
            $newSite->localization->defaultLang = $newSite->localization->lang[0] ?? 'en';
        }
        if (isset($config['lang_display_mode'])) {
            $newSite->localization->langDisplayMode = (string) $config['lang_display_mode'];
        }

        $newSite->options->forceRebuild = true;
        $newSite->options->skipMedia = true;

        $builder = new SiteBuilder($newSite);
        $builder->build();
        ob_end_clean();

        $this->site = $newSite;
    }

    public function downloadTheme(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params(43200);
            session_start();
        }
        if (empty($_SESSION['admin_authenticated'])) {
            $fqdn = rtrim($this->site->metadata->fqdn ?? '', '/');
            $this->redirect($fqdn . '/admin/config');
            return;
        }
        $slug = trim((string) ($_GET['slug'] ?? ''));
        if ($slug === '') {
            $this->redirect('/admin/config');
            return;
        }

        $zipPath = \Indieinabox\Theme\ThemeStarterService::createZipPackage($slug);
        if ($zipPath === null || !file_exists($zipPath)) {
            http_response_code(404);
            echo "Theme package not found: " . htmlspecialchars($slug);
            return;
        }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="theme-' . basename($slug) . '.zip"');
        header('Content-Length: ' . (string) filesize($zipPath));
        readfile($zipPath);
        @unlink($zipPath);
        exit;
    }
}
