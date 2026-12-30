<?php

/**
 * @file plugins/generic/userActivityPlugin/classes/handlers/UserActivityHandler.php
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3.
 *
 * @class UserActivityHandler
 * @ingroup plugins_generic_userActivityPlugin
 *
 * @brief Admin-only page and AJAX handler for viewing, filtering, inspecting,
 *        and exporting all system-wide user activities and database audit logs.
 */

namespace APP\plugins\generic\userActivityPlugin\classes\handlers;

use APP\core\Application;
use APP\handler\Handler;
use APP\plugins\generic\userActivityPlugin\classes\UserActivityHelper;
use APP\plugins\generic\userActivityPlugin\classes\UserActivityRecorder;
use APP\plugins\generic\userActivityPlugin\UserActivityPlugin;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\DB;
use PKP\core\JSONMessage;
use PKP\plugins\PluginRegistry;
use PKP\security\authorization\PolicySet;
use PKP\security\authorization\RoleBasedHandlerOperationPolicy;
use PKP\security\authorization\UserRolesRequiredPolicy;
use PKP\security\Role;

class UserActivityHandler extends Handler
{
    /** @var bool Handler is a backend management page */
    public $_isBackendPage = true;

    /** @var UserActivityPlugin|null Plugin reference */
    protected ?UserActivityPlugin $plugin = null;

    /**
     * Constructor
     */
    public function __construct(?UserActivityPlugin $plugin = null)
    {
        parent::__construct();
        $this->plugin = $plugin;

        // Restrict EVERY operation strictly to Site Administrator (ROLE_ID_SITE_ADMIN)
        $this->addRoleAssignment(
            [Role::ROLE_ID_SITE_ADMIN],
            ['index', 'fetchLogs', 'fetchStats', 'viewDetails', 'exportCsv', 'exportJson', 'purgeLogs']
        );
    }

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new UserRolesRequiredPolicy($request), true);

        $rolePolicy = new PolicySet(PolicySet::COMBINING_PERMIT_OVERRIDES);
        foreach ($roleAssignments as $role => $operations) {
            $rolePolicy->addPolicy(new RoleBasedHandlerOperationPolicy($request, $role, $operations));
        }
        $this->addPolicy($rolePolicy);

        $authorized = parent::authorize($request, $args, $roleAssignments);
        if (!$authorized || !UserActivityHelper::isCurrentUserAdmin($request)) {
            return false;
        }

        return true;
    }

    /**
     * Get the plugin instance
     */
    protected function getPlugin(): UserActivityPlugin
    {
        if (!$this->plugin) {
            $this->plugin = PluginRegistry::getPlugin('generic', 'useractivityplugin')
                ?: PluginRegistry::loadPlugin('generic', 'userActivityPlugin')
                ?: new UserActivityPlugin();
        }
        return $this->plugin;
    }

    /**
     * Enforce admin check and terminate with 403 if not Site Admin
     */
    protected function assertAdminOrAbort($request): void
    {
        if (!UserActivityHelper::isCurrentUserAdmin($request)) {
            header('HTTP/1.1 403 Forbidden');
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Forbidden: Site Administrator access required.']);
            exit;
        }
    }

    /**
     * Main dashboard page (`index` operation)
     */
    public function index($args, $request)
    {
        $this->assertAdminOrAbort($request);
        $this->setupTemplate($request);

        UserActivityHelper::ensureTableExists();
        UserActivityRecorder::flushPendingLogs();

        $plugin = $this->getPlugin();
        $templateMgr = TemplateManager::getManager($request);

        $baseUrl = $request->getBaseUrl();
        $pluginUrl = $baseUrl . '/' . $plugin->getPluginPath();

        $templateMgr->addStyleSheet(
            'userActivityPluginCss',
            $pluginUrl . '/css/userActivity.css',
            ['contexts' => ['backend']]
        );
        $templateMgr->addJavaScript(
            'userActivityPluginJs',
            $pluginUrl . '/js/userActivity.js',
            ['contexts' => ['backend']]
        );

        // Use cached stats for instant page load; if cold, JS loads them asynchronously via fetchStats
        $stats = $this->getCachedSummaryStats();
        $filterOptions = $this->getFilterOptions();

        // Build initial page of logs using fast keyset pagination (no COUNT(*) or OFFSET)
        $queryResult = $this->queryLogs($request, 25);

        $apiUrls = [
            'fetchLogs' => $plugin->getPageUrl($request, 'fetchLogs'),
            'fetchStats' => $plugin->getPageUrl($request, 'fetchStats'),
            'viewDetails' => $plugin->getPageUrl($request, 'viewDetails'),
            'exportCsv' => $plugin->getPageUrl($request, 'exportCsv'),
            'exportJson' => $plugin->getPageUrl($request, 'exportJson'),
            'purgeLogs' => $plugin->getPageUrl($request, 'purgeLogs'),
        ];

        $csrfToken = '';
        try {
            $session = $request->getSession();
            $csrfToken = $session && method_exists($session, 'token') ? (string) $session->token() : '';
        } catch (\Throwable) {
        }

        $templateMgr->assign([
            'pageTitle' => UserActivityHelper::translate('plugins.generic.userActivityPlugin.pageTitle', [], 'System User Activity & Database Audit Log'),
            'stats' => $stats,
            'filterOptions' => $filterOptions,
            'initialLogs' => $queryResult['items'],
            'pagination' => $queryResult['pagination'],
            'apiUrls' => $apiUrls,
            'apiUrlsJson' => json_encode($apiUrls, JSON_UNESCAPED_SLASHES),
            'csrfToken' => $csrfToken,
            'isModal' => (bool) $request->getUserVar('modal'),
        ]);

        // If invoked via ComponentRouter ($$$call$$$) without modal flag, redirect cleanly to the PageRouter URL
        if ($request->getUserVar('modal')) {
            return new JSONMessage(true, $templateMgr->fetch($plugin->getTemplateResource('dashboardModal.tpl')));
        }
        if (str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '$$$call$$$')) {
            $request->redirectUrl($plugin->getPageUrl($request, 'index'));
            return;
        }

        return $templateMgr->display($plugin->getTemplateResource('dashboard.tpl'));
    }

    /**
     * Render the interactive dashboard inside an AjaxModal (when opened via Plugin Gallery manage verb)
     */
    public function renderModalDashboard($request): JSONMessage
    {
        $this->assertAdminOrAbort($request);
        UserActivityHelper::ensureTableExists();
        UserActivityRecorder::flushPendingLogs();

        $plugin = $this->getPlugin();
        $templateMgr = TemplateManager::getManager($request);

        $baseUrl = $request->getBaseUrl();
        $pluginUrl = $baseUrl . '/' . $plugin->getPluginPath();

        $stats = $this->getCachedSummaryStats() ?? $this->getSummaryStats();
        $filterOptions = $this->getFilterOptions();
        $queryResult = $this->queryLogs($request, 25);

        $apiUrls = [
            'fetchLogs' => $plugin->getPageUrl($request, 'fetchLogs'),
            'fetchStats' => $plugin->getPageUrl($request, 'fetchStats'),
            'viewDetails' => $plugin->getPageUrl($request, 'viewDetails'),
            'exportCsv' => $plugin->getPageUrl($request, 'exportCsv'),
            'exportJson' => $plugin->getPageUrl($request, 'exportJson'),
            'purgeLogs' => $plugin->getPageUrl($request, 'purgeLogs'),
        ];

        $templateMgr->assign([
            'pageTitle' => UserActivityHelper::translate('plugins.generic.userActivityPlugin.pageTitle', [], 'System User Activity & Database Audit Log'),
            'stats' => $stats,
            'filterOptions' => $filterOptions,
            'initialLogs' => $queryResult['items'],
            'pagination' => $queryResult['pagination'],
            'apiUrls' => $apiUrls,
            'apiUrlsJson' => json_encode($apiUrls, JSON_UNESCAPED_SLASHES),
            'pluginCssUrl' => $pluginUrl . '/css/userActivity.css',
            'pluginJsUrl' => $pluginUrl . '/js/userActivity.js',
            'fullPageUrl' => $plugin->getPageUrl($request, 'index'),
            'isModal' => true,
        ]);

        return new JSONMessage(true, $templateMgr->fetch($plugin->getTemplateResource('dashboardModal.tpl')));
    }

    /**
     * AJAX endpoint: Fetch filtered & keyset-paginated logs (fast, no COUNT(*) or stats scan)
     */
    public function fetchLogs($args, $request)
    {
        $this->assertAdminOrAbort($request);
        UserActivityHelper::ensureTableExists();
        UserActivityRecorder::flushPendingLogs();

        $perPage = min(200, max(10, (int) ($request->getUserVar('perPage') ?: 25)));
        $beforeId = $request->getUserVar('beforeId') ? (int) $request->getUserVar('beforeId') : null;
        $afterId = $request->getUserVar('afterId') ? (int) $request->getUserVar('afterId') : null;
        $page = max(1, (int) ($request->getUserVar('page') ?: 1));

        $result = $this->queryLogs($request, $perPage, $beforeId, $afterId, $page);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => true,
            'stats' => $this->getCachedSummaryStats(),
            'items' => $result['items'],
            'pagination' => $result['pagination'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * AJAX endpoint: Fetch summary KPI stats asynchronously so page load never blocks
     */
    public function fetchStats($args, $request)
    {
        $this->assertAdminOrAbort($request);
        UserActivityHelper::ensureTableExists();

        $bypassCache = (bool) $request->getUserVar('refresh');
        $stats = $this->getSummaryStats($bypassCache);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => true,
            'stats' => $stats,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * AJAX endpoint: View full details of a single activity record
     */
    public function viewDetails($args, $request)
    {
        $this->assertAdminOrAbort($request);
        UserActivityHelper::ensureTableExists();

        $activityId = (int) ($request->getUserVar('activityId') ?: ($args[0] ?? 0));
        $row = DB::table('user_activity_logs')->where('activity_id', $activityId)->first();

        if (!$row) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => false, 'error' => 'Activity record not found.']);
            exit;
        }

        $formatted = $this->formatActivityRow($row, true);

        if ($request->getUserVar('format') === 'html') {
            $templateMgr = TemplateManager::getManager($request);
            $templateMgr->assign(['item' => $formatted]);
            return new JSONMessage(true, $templateMgr->fetch($this->getPlugin()->getTemplateResource('activityDetailModal.tpl')));
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => true,
            'item' => $formatted,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Neutralize spreadsheet formula injection characters in CSV cells
     */
    protected function sanitizeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * Export filtered activity logs to CSV (streamed to avoid memory exhaustion)
     */
    public function exportCsv($args, $request)
    {
        $this->assertAdminOrAbort($request);
        UserActivityHelper::ensureTableExists();
        UserActivityRecorder::flushPendingLogs();

        $builder = $this->buildFilteredQuery($request);
        $rows = $builder->orderByDesc('activity_id')->limit(10000)->cursor();

        $filename = 'ojs-user-activity-audit-' . date('Y-m-d_His') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        // UTF-8 BOM for Excel
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

        fputcsv($out, [
            'Activity ID',
            'Timestamp',
            'User ID',
            'Username',
            'Full Name',
            'Email',
            'User Roles',
            'Context / Journal',
            'IP Address',
            'Category',
            'Event Type',
            'Operation',
            'Database Table',
            'Record ID',
            'Action Summary',
            'HTTP Method',
            'Request URL',
            'Old Values (JSON)',
            'New Values (JSON)',
            'Where Conditions (JSON)',
            'SQL Query',
            'User Agent',
        ]);

        foreach ($rows as $r) {
            fputcsv($out, [
                $r->activity_id,
                $r->created_at,
                $r->user_id ?? '',
                $this->sanitizeCsvCell($r->username ?? 'System / Guest'),
                $this->sanitizeCsvCell($r->user_full_name ?? ''),
                $this->sanitizeCsvCell($r->user_email ?? ''),
                $this->sanitizeCsvCell($r->user_roles ?? ''),
                $this->sanitizeCsvCell($r->context_path ?? 'site'),
                $this->sanitizeCsvCell($r->ip_address ?? ''),
                $this->sanitizeCsvCell($r->event_category),
                $this->sanitizeCsvCell($r->event_type),
                $this->sanitizeCsvCell($r->operation ?? ''),
                $this->sanitizeCsvCell($r->table_name ?? ''),
                $this->sanitizeCsvCell($r->record_id ?? ''),
                $this->sanitizeCsvCell($r->action_summary),
                $this->sanitizeCsvCell($r->http_method ?? ''),
                $this->sanitizeCsvCell($r->request_url ?? ''),
                $this->sanitizeCsvCell($r->old_values ?? ''),
                $this->sanitizeCsvCell($r->new_values ?? ''),
                $this->sanitizeCsvCell($r->where_conditions ?? ''),
                $this->sanitizeCsvCell($r->sql_query ?? ''),
                $this->sanitizeCsvCell($r->user_agent ?? ''),
            ]);
        }

        fclose($out);
        exit;
    }

    /**
     * Export filtered activity logs to JSON (streamed to avoid memory exhaustion)
     */
    public function exportJson($args, $request)
    {
        $this->assertAdminOrAbort($request);
        UserActivityHelper::ensureTableExists();
        UserActivityRecorder::flushPendingLogs();

        $builder = $this->buildFilteredQuery($request);
        $rows = $builder->orderByDesc('activity_id')->limit(10000)->cursor();

        $filename = 'ojs-user-activity-audit-' . date('Y-m-d_His') . '.json';

        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo '{"exportedAt":' . json_encode(date('c')) . ',"records":[';
        $first = true;
        $count = 0;
        foreach ($rows as $r) {
            if (!$first) {
                echo ',';
            }
            $first = false;
            $count++;
            echo json_encode($this->formatActivityRow($r, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        echo '],"totalExported":' . $count . '}';
        exit;
    }

    /**
     * Admin action to purge logs older than N days (or all logs if days=0)
     */
    public function purgeLogs($args, $request)
    {
        $this->assertAdminOrAbort($request);
        UserActivityHelper::ensureTableExists();

        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('HTTP/1.1 405 Method Not Allowed');
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => false, 'error' => 'Method not allowed']);
            exit;
        }

        if (!$request->checkCSRF()) {
            header('HTTP/1.1 403 Forbidden');
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => false, 'error' => 'Invalid CSRF token.']);
            exit;
        }

        $days = (int) ($request->getUserVar('days') ?? 90);
        $deletedCount = 0;

        if ($days <= 0) {
            $deletedCount = (int) DB::table('user_activity_logs')->count();
            DB::table('user_activity_logs')->truncate();
        } else {
            $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
            // Portable batched deletes (works on both MySQL and PostgreSQL without DELETE ... LIMIT)
            do {
                $ids = DB::table('user_activity_logs')
                    ->where('created_at', '<', $cutoff)
                    ->limit(5000)
                    ->pluck('activity_id')
                    ->toArray();

                if (empty($ids)) {
                    break;
                }

                $batchDeleted = DB::table('user_activity_logs')
                    ->whereIn('activity_id', $ids)
                    ->delete();
                $deletedCount += $batchDeleted;
            } while ($batchDeleted > 0);
        }

        // Record that the admin purged logs
        UserActivityRecorder::recordActivity([
            'event_category' => 'settings',
            'event_type' => 'AUDIT_LOGS_PURGED',
            'action_summary' => $days <= 0
                ? "Admin Purged All Activity Logs ({$deletedCount} records deleted)"
                : "Admin Purged Activity Logs Older Than {$days} Days ({$deletedCount} records deleted)",
            'table_name' => 'user_activity_logs',
            'operation' => 'DELETE',
        ]);
        UserActivityRecorder::flushPendingLogs();

        // Invalidate cached summary stats and filter options
        if (class_exists(\Illuminate\Support\Facades\Cache::class)) {
            try {
                \Illuminate\Support\Facades\Cache::forget('ua_summary_stats');
                \Illuminate\Support\Facades\Cache::forget('ua_filter_options');
            } catch (\Throwable) {
            }
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => true,
            'deletedCount' => $deletedCount,
            'stats' => $this->getSummaryStats(true),
        ]);
        exit;
    }

    // =========================================================================
    // Query & Formatting Helpers
    // =========================================================================

    /**
     * Build the filtered Eloquent/QueryBuilder instance from request parameters
     */
    protected function buildFilteredQuery($request)
    {
        $q = DB::table('user_activity_logs');

        $search = trim((string) $request->getUserVar('search'));
        $category = trim((string) $request->getUserVar('category'));
        $operation = trim((string) $request->getUserVar('operation'));
        $tableName = trim((string) $request->getUserVar('tableName'));
        $userId = trim((string) $request->getUserVar('userId'));
        $contextId = trim((string) $request->getUserVar('contextId'));
        $ipAddress = trim((string) $request->getUserVar('ipAddress'));
        $dateFrom = trim((string) $request->getUserVar('dateFrom'));
        $dateTo = trim((string) $request->getUserVar('dateTo'));

        if ($category !== '' && $category !== 'all') {
            $q->where('event_category', $category);
        }

        if ($operation !== '' && $operation !== 'all') {
            $q->where('operation', strtoupper($operation));
        }

        if ($tableName !== '' && $tableName !== 'all') {
            $q->where('table_name', $tableName);
        }

        if ($userId !== '' && $userId !== 'all') {
            if ($userId === 'guest') {
                $q->whereNull('user_id');
            } elseif (is_numeric($userId)) {
                $q->where('user_id', (int) $userId);
            } else {
                $q->where('username', $userId);
            }
        }

        if ($contextId !== '' && $contextId !== 'all') {
            if ($contextId === 'site') {
                $q->whereNull('context_id');
            } elseif (is_numeric($contextId)) {
                $q->where('context_id', (int) $contextId);
            }
        }

        if ($ipAddress !== '') {
            $q->where('ip_address', 'like', $ipAddress . '%');
        }

        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $q->where('created_at', '>=', $dateFrom . ' 00:00:00');
        }

        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $q->where('created_at', '<=', $dateTo . ' 23:59:59');
        }

        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $like = '%' . $search . '%';
                $sub->where('action_summary', 'like', $like)
                    ->orWhere('username', 'like', $like)
                    ->orWhere('user_full_name', 'like', $like)
                    ->orWhere('user_email', 'like', $like)
                    ->orWhere('table_name', 'like', $like)
                    ->orWhere('record_id', 'like', $like)
                    ->orWhere('ip_address', 'like', $like)
                    ->orWhere('event_type', 'like', $like)
                    ->orWhere('request_url', 'like', $like);
            });
        }

        return $q;
    }

    /**
     * Execute keyset-paginated query (O(1) seek on activity_id, no COUNT(*) or OFFSET)
     */
    protected function queryLogs($request, int $perPage = 25, ?int $beforeId = null, ?int $afterId = null, int $page = 1): array
    {
        try {
            $builder = $this->buildFilteredQuery($request);

            // Select only columns needed for the list view (never touch LONGTEXT blobs)
            $builder->select([
                'activity_id', 'user_id', 'username', 'user_full_name', 'user_email',
                'user_roles', 'context_id', 'context_path', 'session_id', 'ip_address',
                'user_agent', 'event_category', 'event_type', 'action_summary',
                'table_name', 'operation', 'record_id', 'http_method', 'request_url',
                'created_at',
            ]);

            $hasPrev = false;
            $hasNext = false;

            if ($beforeId !== null && $beforeId > 0) {
                $rows = $builder
                    ->where('activity_id', '<', $beforeId)
                    ->orderByDesc('activity_id')
                    ->limit($perPage + 1)
                    ->get()
                    ->all();

                $hasNext = count($rows) > $perPage;
                if ($hasNext) {
                    array_pop($rows);
                }
                $hasPrev = true;
            } elseif ($afterId !== null && $afterId > 0) {
                $rows = $builder
                    ->where('activity_id', '>', $afterId)
                    ->orderBy('activity_id', 'asc')
                    ->limit($perPage + 1)
                    ->get()
                    ->all();

                $hasPrev = count($rows) > $perPage;
                if ($hasPrev) {
                    array_pop($rows);
                }
                $rows = array_reverse($rows);
                $hasNext = count($rows) > 0;
            } else {
                $page = 1;
                $rows = $builder
                    ->orderByDesc('activity_id')
                    ->limit($perPage + 1)
                    ->get()
                    ->all();

                $hasNext = count($rows) > $perPage;
                if ($hasNext) {
                    array_pop($rows);
                }
                $hasPrev = false;
            }

            $items = [];
            foreach ($rows as $row) {
                $items[] = $this->formatActivityRow($row, false);
            }

            $count = count($items);
            $firstId = $count > 0 ? $items[0]['activityId'] : null;
            $lastId = $count > 0 ? $items[$count - 1]['activityId'] : null;

            return [
                'items' => $items,
                'pagination' => [
                    'page' => $page,
                    'perPage' => $perPage,
                    'count' => $count,
                    'hasPrev' => $hasPrev,
                    'hasNext' => $hasNext,
                    'firstId' => $firstId,
                    'lastId' => $lastId,
                ],
            ];
        } catch (\Throwable $e) {
            UserActivityHelper::logError('queryLogs error', $e);
            return [
                'items' => [],
                'pagination' => [
                    'page' => 1,
                    'perPage' => $perPage,
                    'count' => 0,
                    'hasPrev' => false,
                    'hasNext' => false,
                    'firstId' => null,
                    'lastId' => null,
                ],
            ];
        }
    }

    /**
     * Format a database row from `user_activity_logs` for UI rendering
     */
    protected function formatActivityRow(object $row, bool $includeFullPayloads = false): array
    {
        $catBadge = UserActivityHelper::getCategoryBadge((string) $row->event_category);
        $opBadge = UserActivityHelper::getOperationBadge($row->operation);
        $humanTable = $row->table_name ? UserActivityHelper::formatTableName((string) $row->table_name) : '-';

        $hasDiff = isset($row->has_diff)
            ? (bool) $row->has_diff
            : (!empty($row->old_values) || !empty($row->new_values));

        $hasSql = isset($row->has_sql)
            ? (bool) $row->has_sql
            : (!empty($row->sql_query));

        $item = [
            'activityId' => (int) $row->activity_id,
            'userId' => $row->user_id ? (int) $row->user_id : null,
            'username' => $row->username ?: 'System / Guest',
            'userFullName' => $row->user_full_name ?: ($row->username ?: 'System / Unauthenticated'),
            'userEmail' => $row->user_email ?: '',
            'userRoles' => $row->user_roles ?: 'Guest',
            'contextId' => $row->context_id ? (int) $row->context_id : null,
            'contextPath' => $row->context_path ?: 'site',
            'sessionId' => $row->session_id ?: '',
            'ipAddress' => $row->ip_address ?: '-',
            'userAgent' => $row->user_agent ?: '',
            'eventCategory' => $row->event_category,
            'categoryBadge' => $catBadge,
            'eventType' => $row->event_type,
            'actionSummary' => $row->action_summary,
            'tableName' => $row->table_name ?: '',
            'humanTable' => $humanTable,
            'operation' => $row->operation ?: 'ACTION',
            'operationBadge' => $opBadge,
            'recordId' => $row->record_id ?: '-',
            'httpMethod' => $row->http_method ?: '',
            'requestUrl' => $row->request_url ?: '',
            'createdAt' => $row->created_at,
            'hasDiff' => $hasDiff,
            'hasSql' => $hasSql,
        ];

        if ($includeFullPayloads) {
            $oldVals = isset($row->old_values) && $row->old_values ? json_decode((string) $row->old_values, true) : null;
            $newVals = isset($row->new_values) && $row->new_values ? json_decode((string) $row->new_values, true) : null;
            $whereVals = isset($row->where_conditions) && $row->where_conditions ? json_decode((string) $row->where_conditions, true) : null;
            $metadata = isset($row->metadata) && $row->metadata ? json_decode((string) $row->metadata, true) : null;

            $item['oldValues'] = $oldVals;
            $item['newValues'] = $newVals;
            $item['whereConditions'] = $whereVals;
            $item['oldValuesRaw'] = isset($row->old_values) && $row->old_values ? json_encode($oldVals, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
            $item['newValuesRaw'] = isset($row->new_values) && $row->new_values ? json_encode($newVals, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
            $item['whereConditionsRaw'] = isset($row->where_conditions) && $row->where_conditions ? json_encode($whereVals, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
            $item['sqlQuery'] = $row->sql_query ?? null;
            $item['requestPayload'] = $row->request_payload ?? null;
            $item['metadata'] = $metadata;
            $item['metadataRaw'] = $metadata ? json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        }

        return $item;
    }

    /**
     * Return cached summary stats if available, or null when cache is cold
     */
    protected function getCachedSummaryStats(): ?array
    {
        if (class_exists(\Illuminate\Support\Facades\Cache::class)) {
            try {
                $cached = \Illuminate\Support\Facades\Cache::get('ua_summary_stats');
                if (is_array($cached) && !empty($cached)) {
                    return $cached;
                }
            } catch (\Throwable) {
            }
        }
        return null;
    }

    /**
     * Fast approximate row count for large tables (falls back to exact COUNT(*) for small tables)
     */
    protected function getFastTotalCount(): int
    {
        try {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'mysql' || $driver === 'mariadb') {
                $row = DB::selectOne(
                    'SELECT TABLE_ROWS as approx_rows FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                    ['user_activity_logs']
                );
                $approx = (int) ($row->approx_rows ?? 0);
                if ($approx >= 20000) {
                    return $approx;
                }
            } elseif ($driver === 'pgsql') {
                $row = DB::selectOne(
                    "SELECT reltuples::bigint AS approx_rows FROM pg_class WHERE relname = ?",
                    ['user_activity_logs']
                );
                $approx = (int) ($row->approx_rows ?? 0);
                if ($approx >= 20000) {
                    return $approx;
                }
            }
        } catch (\Throwable) {
        }

        return (int) DB::table('user_activity_logs')->count();
    }

    /**
     * Get summary counters using fast index-only scans instead of a full-table scan
     */
    public function getSummaryStats(bool $bypassCache = false): array
    {
        try {
            if (!$bypassCache) {
                $cached = $this->getCachedSummaryStats();
                if ($cached !== null) {
                    return $cached;
                }
            }

            $todayStart = date('Y-m-d 00:00:00');

            // Each query uses a dedicated index range scan or loose index scan
            $total = $this->getFastTotalCount();
            $today = (int) DB::table('user_activity_logs')->where('created_at', '>=', $todayStart)->count();
            $logins = (int) DB::table('user_activity_logs')->whereIn('operation', ['LOGIN', 'LOGOUT'])->count();
            $failedLogins = (int) DB::table('user_activity_logs')->where('operation', 'LOGIN_FAILED')->count();
            $dbMutations = max(0, $total - $logins - $failedLogins);
            $activeUsers = DB::table('user_activity_logs')
                ->whereNotNull('user_id')
                ->select('user_id')
                ->groupBy('user_id')
                ->limit(10000)
                ->get()
                ->count();
            $distinctTables = DB::table('user_activity_logs')
                ->where('table_name', '>', '')
                ->select('table_name')
                ->groupBy('table_name')
                ->limit(500)
                ->get()
                ->count();

            $stats = [
                'total' => $total,
                'today' => $today,
                'logins' => $logins,
                'failedLogins' => $failedLogins,
                'dbMutations' => $dbMutations,
                'activeUsers' => $activeUsers,
                'distinctTables' => $distinctTables,
            ];

            if (class_exists(\Illuminate\Support\Facades\Cache::class)) {
                try {
                    \Illuminate\Support\Facades\Cache::put('ua_summary_stats', $stats, 300);
                } catch (\Throwable) {
                }
            }

            return $stats;
        } catch (\Throwable $e) {
            UserActivityHelper::logError('getSummaryStats error', $e);
            return [
                'total' => 0,
                'today' => 0,
                'logins' => 0,
                'failedLogins' => 0,
                'dbMutations' => 0,
                'activeUsers' => 0,
                'distinctTables' => 0,
            ];
        }
    }

    /**
     * Get distinct tables, users, and journals for filter dropdowns
     */
    protected function getFilterOptions(): array
    {
        try {
            if (class_exists(\Illuminate\Support\Facades\Cache::class)) {
                try {
                    $cached = \Illuminate\Support\Facades\Cache::get('ua_filter_options');
                    if (is_array($cached) && !empty($cached['tables'])) {
                        return $cached;
                    }
                } catch (\Throwable) {
                }
            }

            // Tables: Use GROUP BY with range predicate to enable Loose Index Scan on ual_table_activity_idx
            $tables = [];
            try {
                $tables = DB::table('user_activity_logs')
                    ->where('table_name', '>', '')
                    ->select('table_name')
                    ->groupBy('table_name')
                    ->limit(150)
                    ->pluck('table_name')
                    ->toArray();
                sort($tables);
            } catch (\Throwable) {
            }

            $tableOptions = [];
            foreach ($tables as $t) {
                $tableOptions[] = [
                    'value' => $t,
                    'label' => UserActivityHelper::formatTableName($t) . " ({$t})",
                ];
            }

            // Users: Fetch up to 300 distinct users first, then batch-load their names to avoid Cartesian joins
            $userOptions = [];
            try {
                $users = DB::table('users')
                    ->select('user_id', 'username')
                    ->orderBy('username')
                    ->limit(300)
                    ->get();

                $userIds = $users->pluck('user_id')->toArray();
                $givenNames = [];
                $familyNames = [];

                if (!empty($userIds)) {
                    $settings = DB::table('user_settings')
                        ->whereIn('user_id', $userIds)
                        ->whereIn('setting_name', ['givenName', 'familyName'])
                        ->select('user_id', 'setting_name', 'setting_value')
                        ->get();

                    foreach ($settings as $s) {
                        if ($s->setting_name === 'givenName' && !isset($givenNames[$s->user_id]) && $s->setting_value !== '') {
                            $givenNames[$s->user_id] = $s->setting_value;
                        } elseif ($s->setting_name === 'familyName' && !isset($familyNames[$s->user_id]) && $s->setting_value !== '') {
                            $familyNames[$s->user_id] = $s->setting_value;
                        }
                    }
                }

                foreach ($users as $u) {
                    $fullName = trim(($givenNames[$u->user_id] ?? '') . ' ' . ($familyNames[$u->user_id] ?? ''));
                    $label = ($fullName ?: $u->username) . ($u->username ? " (@{$u->username})" : '') . " [#{$u->user_id}]";
                    $userOptions[] = [
                        'value' => $u->user_id,
                        'label' => $label,
                    ];
                }
            } catch (\Throwable) {
            }

            $journals = [];
            try {
                $journalRows = DB::table('journals')->select('journal_id', 'path')->orderBy('seq')->get();
                foreach ($journalRows as $j) {
                    $journals[] = [
                        'value' => $j->journal_id,
                        'label' => $j->path . " (ID: {$j->journal_id})",
                    ];
                }
            } catch (\Throwable) {
            }

            $result = [
                'tables' => $tableOptions,
                'users' => $userOptions,
                'journals' => $journals,
            ];

            if (class_exists(\Illuminate\Support\Facades\Cache::class)) {
                try {
                    \Illuminate\Support\Facades\Cache::put('ua_filter_options', $result, 300);
                } catch (\Throwable) {
                }
            }

            return $result;
        } catch (\Throwable) {
            return [
                'tables' => [],
                'users' => [],
                'journals' => [],
            ];
        }
    }
}
