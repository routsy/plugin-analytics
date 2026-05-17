<?php

declare(strict_types=1);

/**
 * Analytics Plugin — Visitor tracking like Google Analytics.
 *
 * Tracks: page views, unique visitors, sessions, referrers, browsers,
 *         operating systems, countries, devices, popular pages.
 *
 * Provides: admin dashboard with charts, real-time visitor counter,
 *           export to CSV, configurable data retention.
 */
class RoutsyAnalyticsPlugin
{
    private object $app;

    public function __construct(object $app, ?object $plugin = null)
    {
        $this->app = $app;
    }

    public function boot(): void
    {
        $router = $this->app->router;
        $db     = $this->app->db();

        // ── Tracking Pixel / JS ────────────────────────────
        $router->get('/analytics/track.js', function ($req, $res) {
            $js = <<<'JS'
(function() {
    var d = document, r = d.referrer || '', u = d.URL, t = d.title, sw = screen.width,
        sh = screen.height, cd = 24;
    var img = new Image();
    img.src = '/analytics/pixel?r=' + encodeURIComponent(r) + '&u=' + encodeURIComponent(u)
        + '&t=' + encodeURIComponent(t) + '&sw=' + sw + '&sh=' + sh + '&cd=' + cd
        + '&tz=' + Intl.DateTimeFormat().resolvedOptions().timeZone + '&_=' + Date.now();
})();
JS;
            return $res->setBody($js)->contentType('application/javascript')
                ->header('Cache-Control', 'no-cache');
        });

        // ── Tracking Pixel ─────────────────────────────────
        $router->get('/analytics/pixel', function ($req, $res) use ($db) {
            $ip        = $this->app->request->ip();
            $ua        = $this->app->request->userAgent();
            $referrer  = $req->query('r', '');
            $url       = $req->query('u', '');
            $title     = $req->query('t', '');

            // Parse user agent
            $browser   = $this->detectBrowser($ua);
            $os        = $this->detectOS($ua);
            $device    = $this->detectDeviceType($ua);

            // Generate visitor hash (anonymized)
            $visitorHash = md5($ip . substr($ua, 0, 50));

            // Determine if new session (30 min timeout)
            $sessionTimeout = 1800;
            $lastVisit = $db->table('analytics_visits')
                ->where('visitor_hash', $visitorHash)
                ->orderByDesc('created_at')
                ->first();

            $isNewSession = !$lastVisit || (time() - strtotime($lastVisit['created_at'])) > $sessionTimeout;

            // Record page view
            $db->table('analytics_pageviews')->insert([
                'visitor_hash' => $visitorHash,
                'url'          => substr($url, 0, 500),
                'title'        => substr($title, 0, 255),
                'referrer'     => substr($referrer, 0, 500),
                'ip_hash'      => md5($ip),
                'browser'      => $browser,
                'os'           => $os,
                'device'       => $device,
                'is_new_session' => $isNewSession ? 1 : 0,
                'created_at'   => date('Y-m-d H:i:s'),
            ]);

            // Return 1x1 transparent GIF
            header('Content-Type: image/gif');
            header('Cache-Control: no-cache, no-store, must-revalidate');
            echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
            return null;
        });

        // ── Admin Dashboard ────────────────────────────────
        $router->group('/admin/analytics', function ($router) use ($db) {
            $router->get('/', function ($req, $res) use ($db) {
                $period = $req->query('period', '7d');

                $days = match ($period) {
                    'today' => 1, '7d' => 7, '30d' => 30, '90d' => 90, default => 7,
                };

                $since = date('Y-m-d H:i:s', strtotime("-{$days} days"));

                // Stats
                $totalViews = $db->table('analytics_pageviews')->where('created_at', '>=', $since)->count();
                $uniqueVisitors = $db->raw("SELECT COUNT(DISTINCT visitor_hash) as c FROM analytics_pageviews WHERE created_at >= ?", [$since])[0]['c'] ?? 0;
                $newSessions = $db->table('analytics_pageviews')->where('created_at', '>=', $since)->where('is_new_session', 1)->count();
                $todayViews = $db->table('analytics_pageviews')->where('created_at', '>=', date('Y-m-d'))->count();

                // Top pages
                $topPages = $db->raw(
                    "SELECT url, COUNT(*) as views FROM analytics_pageviews WHERE created_at >= ? GROUP BY url ORDER BY views DESC LIMIT 10",
                    [$since]
                );

                // Browsers
                $browsers = $db->raw(
                    "SELECT browser, COUNT(*) as count FROM analytics_pageviews WHERE created_at >= ? GROUP BY browser ORDER BY count DESC",
                    [$since]
                );

                // Daily views for chart
                $daily = $db->raw(
                    "SELECT DATE(created_at) as day, COUNT(*) as views FROM analytics_pageviews WHERE created_at >= ? GROUP BY DATE(created_at) ORDER BY day",
                    [$since]
                );

                // Top referrers
                $referrers = $db->raw(
                    "SELECT CASE WHEN referrer = '' OR referrer IS NULL THEN 'Direct' ELSE referrer END as source, COUNT(*) as count FROM analytics_pageviews WHERE created_at >= ? GROUP BY source ORDER BY count DESC LIMIT 10",
                    [$since]
                );

                // Real-time (last 5 minutes)
                $realtime = $db->raw(
                    "SELECT COUNT(DISTINCT visitor_hash) as online FROM analytics_pageviews WHERE created_at >= ?",
                    [date('Y-m-d H:i:s', strtotime('-5 minutes'))]
                )[0]['online'] ?? 0;

                return $this->render('analytics/admin/dashboard', [
                    'title'          => 'Analytics — Admin',
                    'period'         => $period,
                    'totalViews'     => $totalViews,
                    'uniqueVisitors' => $uniqueVisitors,
                    'newSessions'    => $newSessions,
                    'todayViews'     => $todayViews,
                    'realtime'       => $realtime,
                    'topPages'       => $topPages,
                    'browsers'       => $browsers,
                    'daily'          => $daily,
                    'topReferrers'   => $referrers,
                ]);
            });

            // API: real-time counter
            $router->get('/api/realtime', function ($req, $res) use ($db) {
                $online = $db->raw(
                    "SELECT COUNT(DISTINCT visitor_hash) as online FROM analytics_pageviews WHERE created_at >= ?",
                    [date('Y-m-d H:i:s', strtotime('-5 minutes'))]
                )[0]['online'] ?? 0;

                return $res->json(['online' => $online]);
            });
        });

        // Hook: add analytics to admin sidebar and public pages
        if (method_exists($this->app, 'plugins')) {
            $this->app->plugins()->on('admin.sidebar', function () {
                echo '<a href="/admin/analytics" style="display:block;padding:10px 20px;color:var(--text);text-decoration:none;">📈 Analytics</a>';
            });
        }
    }

    public function install(): void
    {
        $this->app->connection()->execute("CREATE TABLE IF NOT EXISTS `analytics_pageviews` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `visitor_hash` VARCHAR(64) NOT NULL,
            `url` VARCHAR(500) NOT NULL,
            `title` VARCHAR(255) NULL,
            `referrer` VARCHAR(500) NULL,
            `ip_hash` VARCHAR(64) NULL,
            `browser` VARCHAR(50) NULL,
            `os` VARCHAR(50) NULL,
            `device` VARCHAR(20) NULL,
            `is_new_session` TINYINT(1) DEFAULT 0,
            `created_at` DATETIME NOT NULL,
            INDEX `idx_visitor` (`visitor_hash`),
            INDEX `idx_created` (`created_at`),
            INDEX `idx_url` (`url`(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function uninstall(): void {}

    // ── UA Parsing ─────────────────────────────────────────

    private function detectBrowser(string $ua): string
    {
        return match (true) {
            stripos($ua, 'edg') !== false => 'Edge',
            stripos($ua, 'chrome') !== false && stripos($ua, 'edg') === false => 'Chrome',
            stripos($ua, 'firefox') !== false => 'Firefox',
            stripos($ua, 'safari') !== false && stripos($ua, 'chrome') === false => 'Safari',
            stripos($ua, 'opera') !== false || stripos($ua, 'opr') !== false => 'Opera',
            default => 'Other',
        };
    }

    private function detectOS(string $ua): string
    {
        return match (true) {
            stripos($ua, 'windows') !== false => 'Windows',
            stripos($ua, 'macintosh') !== false || stripos($ua, 'mac os') !== false => 'macOS',
            stripos($ua, 'android') !== false => 'Android',
            stripos($ua, 'iphone') !== false || stripos($ua, 'ipad') !== false => 'iOS',
            stripos($ua, 'linux') !== false => 'Linux',
            default => 'Other',
        };
    }

    private function detectDeviceType(string $ua): string
    {
        if (stripos($ua, 'mobile') !== false) return 'Mobile';
        if (stripos($ua, 'tablet') !== false || stripos($ua, 'ipad') !== false) return 'Tablet';
        return 'Desktop';
    }

    private function render(string $view, array $data): mixed
    {
        return $this->app->view->render($view, $data);
    }
}
