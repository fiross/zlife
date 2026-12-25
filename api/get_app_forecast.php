<?php
/**
 * Z-Life AI - Behavioral Mood & Sensory Forecast Endpoint
 * 90-Day (3-Month) Longitudinal Synthesis
 *
 * Fetches at least the last 90 days (3 months) of care logs along with
 * active_challenges and diagnostic_summary from master_settings, computes
 * deterministic longitudinal metrics, queries Google Gemini API using those
 * clinical inputs as analytical context (not echoing them verbatim), and
 * outputs strict JSON with transparent source & fallback status headers.
 */

// Enable error logging, suppress direct HTML error display to keep JSON pure
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Ensure proper CORS headers
$origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
if (!headers_sent()) {
    header("Access-Control-Allow-Origin: $origin");
    header("Access-Control-Allow-Credentials: true");
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
    header("Access-Control-Expose-Headers: X-Forecast-Source, X-Forecast-Model");
}

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}

// Helper to load environment variables from .env files
function load_env_file($filePath) {
    $vars = [];
    if (file_exists($filePath) && is_readable($filePath)) {
        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line) || strpos($line, '#') === 0) continue;
            if (strpos($line, '=') !== false) {
                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value, " \t\n\r\0\x0B\"'");
                $vars[$key] = $value;
                if (!getenv($key)) {
                    putenv("$key=$value");
                    $_ENV[$key] = $value;
                }
            }
        }
    }
    return $vars;
}

/**
 * Decode JSON array column safely
 */
function decode_log_array($value): array {
    if (is_array($value)) {
        return array_values(array_filter(array_map('trim', $value), fn($v) => $v !== ''));
    }
    if (!is_string($value) || trim($value) === '') {
        return [];
    }
    $decoded = json_decode($value, true);
    if (is_array($decoded)) {
        return array_values(array_filter(array_map('trim', $decoded), fn($v) => $v !== ''));
    }
    return array_values(array_filter(array_map('trim', explode(',', $value)), fn($v) => $v !== ''));
}

/**
 * Compute deterministic 90-day longitudinal statistics from logs
 */
function compute_longitudinal_analytics(array $logs, array $activeChallenges, string $diagnosticSummary): array {
    $total = count($logs);
    $recent7 = array_slice($logs, 0, 7);

    $sleepAll = [];
    $sleep7 = [];
    $moodCounts90 = [];
    $moodCounts7 = [];
    $behaviorCounts90 = [];
    $behaviorCounts7 = [];
    $interventionCounts90 = [];
    $activityCounts90 = [];
    $foodCounts90 = [];
    $medCounts90 = [];
    $weekdayStats = [];

    $overloadMoods = ['Sensory Overload', 'Aggressive'];
    $tensionMoods = ['Anxiety', 'Tense', 'Hyperactive', 'Withdrawn'];
    $positiveMoods = ['Calm', 'Happy', 'Regulated'];

    $overload90 = 0;
    $overload7 = 0;
    $tension7 = 0;
    $positive7 = 0;
    $cycleDays90 = 0;
    $cycleOverload90 = 0;
    $currentlyMenstruating = false;
    $currentFlow = null;

    foreach ($logs as $idx => $log) {
        $isRecent7 = ($idx < 7);
        $sleep = isset($log['sleep_hours']) ? (float)$log['sleep_hours'] : 0.0;
        $mood = trim($log['mood'] ?? '');
        $date = $log['date'] ?? '';
        $isMenstruating = !empty($log['is_menstruating']);
        $flow = $log['flow_intensity'] ?? null;

        if ($sleep > 0) {
            $sleepAll[] = $sleep;
            if ($isRecent7) {
                $sleep7[] = $sleep;
            }
        }

        if ($mood !== '') {
            $moodCounts90[$mood] = ($moodCounts90[$mood] ?? 0) + 1;
            if ($isRecent7) {
                $moodCounts7[$mood] = ($moodCounts7[$mood] ?? 0) + 1;
            }
        }

        $isOverload = in_array($mood, $overloadMoods, true);
        $isTension = in_array($mood, $tensionMoods, true);
        $isPositive = in_array($mood, $positiveMoods, true);

        if ($isOverload) {
            $overload90++;
            if ($isRecent7) $overload7++;
        } elseif ($isRecent7 && $isTension) {
            $tension7++;
        } elseif ($isRecent7 && $isPositive) {
            $positive7++;
        }

        if ($idx === 0 && $isMenstruating) {
            $currentlyMenstruating = true;
            $currentFlow = $flow ?: 'Medium';
        }
        if ($isMenstruating) {
            $cycleDays90++;
            if ($isOverload || $isTension) {
                $cycleOverload90++;
            }
        }

        foreach (($log['sensory_behaviors'] ?? []) as $b) {
            $behaviorCounts90[$b] = ($behaviorCounts90[$b] ?? 0) + 1;
            if ($isRecent7) {
                $behaviorCounts7[$b] = ($behaviorCounts7[$b] ?? 0) + 1;
            }
        }
        foreach (($log['interventions'] ?? []) as $iv) {
            $interventionCounts90[$iv] = ($interventionCounts90[$iv] ?? 0) + 1;
        }
        foreach (($log['activities'] ?? []) as $act) {
            $activityCounts90[$act] = ($activityCounts90[$act] ?? 0) + 1;
        }
        foreach (($log['food'] ?? []) as $f) {
            $foodCounts90[$f] = ($foodCounts90[$f] ?? 0) + 1;
        }
        foreach (($log['medications'] ?? []) as $med) {
            $medCounts90[$med] = ($medCounts90[$med] ?? 0) + 1;
        }

        if ($date !== '') {
            $ts = strtotime($date . ' 12:00:00');
            if ($ts !== false) {
                $dow = date('l', $ts);
                if (!isset($weekdayStats[$dow])) {
                    $weekdayStats[$dow] = [
                        'count' => 0,
                        'overload' => 0,
                        'tension' => 0,
                        'positive' => 0,
                        'sleep_sum' => 0.0,
                        'sleep_count' => 0,
                        'behaviors' => [],
                        'interventions' => []
                    ];
                }
                $weekdayStats[$dow]['count']++;
                if ($isOverload) $weekdayStats[$dow]['overload']++;
                elseif ($isTension) $weekdayStats[$dow]['tension']++;
                elseif ($isPositive) $weekdayStats[$dow]['positive']++;
                if ($sleep > 0) {
                    $weekdayStats[$dow]['sleep_sum'] += $sleep;
                    $weekdayStats[$dow]['sleep_count']++;
                }
                foreach (($log['sensory_behaviors'] ?? []) as $b) {
                    $weekdayStats[$dow]['behaviors'][$b] = ($weekdayStats[$dow]['behaviors'][$b] ?? 0) + 1;
                }
                foreach (($log['interventions'] ?? []) as $iv) {
                    $weekdayStats[$dow]['interventions'][$iv] = ($weekdayStats[$dow]['interventions'][$iv] ?? 0) + 1;
                }
            }
        }
    }

    arsort($moodCounts90);
    arsort($moodCounts7);
    arsort($behaviorCounts90);
    arsort($behaviorCounts7);
    arsort($interventionCounts90);
    arsort($activityCounts90);
    arsort($foodCounts90);
    arsort($medCounts90);

    $avgSleep90 = !empty($sleepAll) ? round(array_sum($sleepAll) / count($sleepAll), 2) : null;
    $avgSleep7 = !empty($sleep7) ? round(array_sum($sleep7) / count($sleep7), 2) : null;
    $sleepDelta = ($avgSleep90 !== null && $avgSleep7 !== null) ? round($avgSleep7 - $avgSleep90, 2) : null;

    // Sleep-linked overload comparison
    $overloadSleepVals = [];
    $calmSleepVals = [];
    foreach ($logs as $log) {
        $sl = isset($log['sleep_hours']) ? (float)$log['sleep_hours'] : 0.0;
        if ($sl <= 0) continue;
        $m = trim($log['mood'] ?? '');
        if (in_array($m, $overloadMoods, true) || in_array($m, $tensionMoods, true)) {
            $overloadSleepVals[] = $sl;
        } elseif (in_array($m, $positiveMoods, true)) {
            $calmSleepVals[] = $sl;
        }
    }
    $avgSleepDysregulated = !empty($overloadSleepVals) ? round(array_sum($overloadSleepVals) / count($overloadSleepVals), 2) : null;
    $avgSleepRegulated = !empty($calmSleepVals) ? round(array_sum($calmSleepVals) / count($calmSleepVals), 2) : null;

    // Format weekday profile
    $formattedWeekdays = [];
    foreach ($weekdayStats as $dow => $st) {
        arsort($st['behaviors']);
        arsort($st['interventions']);
        $formattedWeekdays[$dow] = [
            'days_logged' => $st['count'],
            'overload_rate_pct' => $st['count'] > 0 ? round(($st['overload'] / $st['count']) * 100) : 0,
            'dysregulation_rate_pct' => $st['count'] > 0 ? round((($st['overload'] + $st['tension']) / $st['count']) * 100) : 0,
            'avg_sleep' => $st['sleep_count'] > 0 ? round($st['sleep_sum'] / $st['sleep_count'], 1) : null,
            'top_behaviors' => array_slice(array_keys($st['behaviors']), 0, 2),
            'top_interventions' => array_slice(array_keys($st['interventions']), 0, 2)
        ];
    }

    // Recent notable notes
    $recentNotes = [];
    foreach ($recent7 as $l) {
        $n = trim($l['notes'] ?? '');
        if ($n !== '') {
            $recentNotes[] = $l['date'] . ': ' . mb_substr($n, 0, 140);
        }
        if (count($recentNotes) >= 3) break;
    }

    // Date range
    $dates = array_filter(array_column($logs, 'date'));
    $oldestDate = !empty($dates) ? min($dates) : null;
    $latestDate = !empty($dates) ? max($dates) : null;

    // Dominant clinical markers extracted from diagnostic_summary for analytical grounding
    $diagLower = strtolower($diagnosticSummary);
    $clinicalFlags = [];
    if (strpos($diagLower, 'asd') !== false || strpos($diagLower, 'autism') !== false) $clinicalFlags[] = 'ASD sensory threshold sensitivity';
    if (strpos($diagLower, 'adhd') !== false) $clinicalFlags[] = 'ADHD arousal & executive-transition load';
    if (strpos($diagLower, 'deep pressure') !== false || strpos($diagLower, 'compression') !== false) $clinicalFlags[] = 'responds to proprioceptive deep pressure';
    if (strpos($diagLower, 'earmuff') !== false || strpos($diagLower, 'auditory') !== false || strpos($diagLower, 'noise') !== false) $clinicalFlags[] = 'auditory dampening support';
    if (strpos($diagLower, 'visual') !== false || strpos($diagLower, 'timer') !== false) $clinicalFlags[] = 'visual predictability & timers';
    if (strpos($diagLower, 'warmth') !== false || strpos($diagLower, 'blanket') !== false) $clinicalFlags[] = 'neutral warmth grounding';

    return [
        'days_analyzed' => $total,
        'date_range' => ['from' => $oldestDate, 'to' => $latestDate],
        'avg_sleep_90d' => $avgSleep90,
        'avg_sleep_7d' => $avgSleep7,
        'sleep_delta_7d_vs_90d' => $sleepDelta,
        'avg_sleep_on_regulated_days' => $avgSleepRegulated,
        'avg_sleep_on_dysregulated_days' => $avgSleepDysregulated,
        'recent_7d_days_count' => count($recent7),
        'recent_7d_overload_days' => $overload7,
        'recent_7d_tension_days' => $tension7,
        'recent_7d_positive_days' => $positive7,
        'total_90d_overload_days' => $overload90,
        'mood_counts_90d' => array_slice($moodCounts90, 0, 8, true),
        'mood_counts_7d' => array_slice($moodCounts7, 0, 6, true),
        'dominant_mood_90d' => !empty($moodCounts90) ? array_key_first($moodCounts90) : null,
        'dominant_mood_7d' => !empty($moodCounts7) ? array_key_first($moodCounts7) : null,
        'top_sensory_behaviors_90d' => array_slice($behaviorCounts90, 0, 5, true),
        'top_sensory_behaviors_7d' => array_slice($behaviorCounts7, 0, 5, true),
        'top_interventions_90d' => array_slice($interventionCounts90, 0, 5, true),
        'top_activities_90d' => array_slice($activityCounts90, 0, 5, true),
        'top_foods_90d' => array_slice($foodCounts90, 0, 4, true),
        'top_medications_90d' => array_slice($medCounts90, 0, 4, true),
        'menstruating_days_90d' => $cycleDays90,
        'currently_menstruating' => $currentlyMenstruating,
        'current_flow' => $currentFlow,
        'cycle_dysregulation_rate_pct' => $cycleDays90 > 0 ? round(($cycleOverload90 / $cycleDays90) * 100) : null,
        'weekday_patterns' => $formattedWeekdays,
        'recent_notes' => $recentNotes,
        'clinical_flags' => $clinicalFlags,
        'active_challenges' => $activeChallenges
    ];
}

// 1. Load Environment Variables from potential locations
$rootDir = dirname(__DIR__);
$envFiles = [
    $rootDir . '/.env',
    $rootDir . '/.env.deploy',
    $rootDir . '/.env.local'
];

$envVars = [];
foreach ($envFiles as $envFile) {
    if (file_exists($envFile)) {
        $loaded = load_env_file($envFile);
        $envVars = array_merge($envVars, $loaded);
    }
}

// Determine Gemini API Key (never hardcode keys in source files)
$geminiApiKey = getenv('GEMINI_API_KEY')
    ?: getenv('G_API_KEY')
    ?: ($envVars['GEMINI_API_KEY'] ?? ($envVars['G_API_KEY'] ?? ''));

// Include Database Configuration
require_once $rootDir . '/config.php';

if (empty($geminiApiKey)) {
    if (defined('GEMINI_API_KEY')) {
        $geminiApiKey = GEMINI_API_KEY;
    } elseif (defined('G_API_KEY')) {
        $geminiApiKey = G_API_KEY;
    }
}

// 2. Fetch Master Settings (Student Profile, active_challenges, diagnostic_summary)
$pdo = get_db_connection();
$masterSettings = get_master_settings($pdo);

// Check if current session is demo mode
$isDemo = (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['role']) && $_SESSION['role'] === 'demo');

if ($isDemo) {
    $childName = 'Alex';
    $childAge = 15;
    $childClass = 'Grade 9';
    $activeChallenges = [
        'Auditory Sensitivity',
        'Sensory Overload',
        'Transitions & Routine Changes',
        'Emotional Regulation'
    ];
    $diagnosticSummary = 'Sample Profile: Level 2 Autism Spectrum Disorder (ASD) and ADHD Combined Type. Highly responsive to deep pressure compression, calm sensory pacing, noise-dampening earmuffs, and predictable visual task timers.';
} else {
    $childName = !empty($masterSettings['z_name']) ? $masterSettings['z_name'] : 'Zeba';
    $childAge = !empty($masterSettings['z_age']) ? (int)$masterSettings['z_age'] : 17;
    $childClass = !empty($masterSettings['z_class']) ? $masterSettings['z_class'] : 'Grade 11';
    $activeChallenges = (!empty($masterSettings['active_challenges']) && is_array($masterSettings['active_challenges']))
        ? $masterSettings['active_challenges']
        : ['Auditory Sensitivity', 'Sensory Overload', 'Transitions & Routine Changes', 'Emotional Regulation'];
    $diagnosticSummary = !empty($masterSettings['diagnostic_summary'])
        ? $masterSettings['diagnostic_summary']
        : 'Level 2 Autism Spectrum Disorder (ASD) and ADHD Combined Type. Highly responsive to deep pressure compression, calm sensory pacing, noise-dampening earmuffs, and predictable visual task timers.';
}

// 3. Fetch at least the last 90 days (3 months) of logs
$lookbackDays = 90;
$cutoffDate = date('Y-m-d', strtotime("-{$lookbackDays} days"));
$logs = [];

if ($isDemo) {
    // Isolated synthetic 90-day dataset for Demo Mode (zero real log access)
    for ($i = 0; $i < 90; $i++) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $dow = date('l', strtotime($d . ' 12:00:00'));
        $isTransitionDay = ($dow === 'Monday' || $dow === 'Thursday');
        $isLowSleep = ($i % 9 === 2) || ($i === 1);
        $isOverloadDay = $isLowSleep && $isTransitionDay;
        $isAnxietyDay = (!$isOverloadDay && ($isLowSleep || ($i % 7 === 4)));
        $isHappyDay = (!$isOverloadDay && !$isAnxietyDay && ($dow === 'Saturday' || $i % 3 === 0));
        $logs[] = [
            'date' => $d,
            'sleep_hours' => $isLowSleep ? 6.2 : ($isHappyDay ? 8.6 : 7.8),
            'mood' => $isOverloadDay ? 'Sensory Overload' : ($isAnxietyDay ? 'Anxiety' : ($isHappyDay ? 'Happy' : 'Calm')),
            'is_menstruating' => false,
            'flow_intensity' => null,
            'medications' => ['Focalin (Morning)', 'Melatonin (Night)'],
            'sensory_behaviors' => $isOverloadDay
                ? ['Ear Covering', 'Sound Sensitivity', 'Impulsive Pacing']
                : ($isAnxietyDay ? ['Sound Sensitivity'] : ['Self-Regulation (Stimming)']),
            'interventions' => $isOverloadDay
                ? ['Joint Compression', 'Earmuffs (Walker\'s Electronics)', 'Neutral Warmth']
                : ['Walk', 'Visual Timer'],
            'activities' => $isHappyDay ? ['Keyboard', 'Pickleball'] : ['Music Class'],
            'food' => $isLowSleep ? ['High-Sugar'] : ['High-Protein/High-Fat'],
            'notes' => $isOverloadDay
                ? 'Sample demo log: Loud hallway transition after short sleep triggered auditory overload.'
                : ''
        ];
    }
} else {
    try {
        // Check if `daily_logs` table exists first, fallback to `z_logs`
        $hasDailyLogs = false;
        try {
            $testStmt = $pdo->query("SELECT 1 FROM daily_logs LIMIT 1");
            if ($testStmt !== false) {
                $hasDailyLogs = true;
            }
        } catch (Exception $e) {
            $hasDailyLogs = false;
        }

        if ($hasDailyLogs) {
            $stmt = $pdo->prepare("
                SELECT date, sleep_hours, mood, medications, sensory_behaviors, interventions
                FROM daily_logs
                WHERE date >= ?
                ORDER BY date DESC
                LIMIT 180
            ");
            $stmt->execute([$cutoffDate]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($rows)) {
                $stmt = $pdo->query("
                    SELECT date, sleep_hours, mood, medications, sensory_behaviors, interventions
                    FROM daily_logs
                    ORDER BY date DESC
                    LIMIT 120
                ");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            foreach ($rows as $r) {
                $logs[] = [
                    'date' => $r['date'] ?? '',
                    'sleep_hours' => isset($r['sleep_hours']) ? (float)$r['sleep_hours'] : 0.0,
                    'mood' => trim($r['mood'] ?? ''),
                    'is_menstruating' => false,
                    'flow_intensity' => null,
                    'medications' => decode_log_array($r['medications'] ?? null),
                    'sensory_behaviors' => decode_log_array($r['sensory_behaviors'] ?? null),
                    'interventions' => decode_log_array($r['interventions'] ?? null),
                    'activities' => [],
                    'food' => [],
                    'notes' => ''
                ];
            }
        } else {
            // Query `z_logs` for at least the last 90 days (3 months) with full clinical domains
            $stmt = $pdo->prepare("
                SELECT log_date, sleep_hours, overall_mood, is_menstruating, flow_intensity,
                       medications_json, sensory_behavior_json, interventions_json,
                       activities_json, food_json, notes
                FROM z_logs
                WHERE log_date >= ?
                ORDER BY log_date DESC
                LIMIT 180
            ");
            $stmt->execute([$cutoffDate]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // If no logs fall strictly inside the last 90 calendar days (e.g. older dataset),
            // pull the latest 120 recorded logs so analysis still reflects real records.
            if (empty($rows)) {
                $stmt = $pdo->query("
                    SELECT log_date, sleep_hours, overall_mood, is_menstruating, flow_intensity,
                           medications_json, sensory_behavior_json, interventions_json,
                           activities_json, food_json, notes
                    FROM z_logs
                    ORDER BY log_date DESC
                    LIMIT 120
                ");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            foreach ($rows as $r) {
                $logs[] = [
                    'date' => $r['log_date'] ?? '',
                    'sleep_hours' => isset($r['sleep_hours']) ? (float)$r['sleep_hours'] : 0.0,
                    'mood' => trim($r['overall_mood'] ?: ''),
                    'is_menstruating' => !empty($r['is_menstruating']),
                    'flow_intensity' => !empty($r['is_menstruating']) ? ($r['flow_intensity'] ?: 'Medium') : null,
                    'medications' => decode_log_array($r['medications_json'] ?? null),
                    'sensory_behaviors' => decode_log_array($r['sensory_behavior_json'] ?? null),
                    'interventions' => decode_log_array($r['interventions_json'] ?? null),
                    'activities' => decode_log_array($r['activities_json'] ?? null),
                    'food' => decode_log_array($r['food_json'] ?? null),
                    'notes' => mb_substr(trim($r['notes'] ?? ''), 0, 220)
                ];
            }
        }
    } catch (Exception $e) {
        error_log("Database error in get_app_forecast.php: " . $e->getMessage());
    }
}

// Re-sort descending by date defensively
usort($logs, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));

// Compute deterministic 90-day clinical analytics
$analytics = compute_longitudinal_analytics($logs, $activeChallenges, $diagnosticSummary);

// Resolve target forecast dates for next 3 days
$targetDays = [];
for ($offset = 1; $offset <= 3; $offset++) {
    $ts = strtotime("+{$offset} days");
    $targetDays[] = [
        'date' => date('Y-m-d', $ts),
        'day' => date('l', $ts)
    ];
}

// 4. Data-aware cache management (invalidates immediately when logs, profile, date, or model change)
$preferredModel = getenv('GEMINI_MODEL') ?: ($envVars['GEMINI_MODEL'] ?? null);
$forceRefresh = isset($_GET['refresh']) || isset($_GET['force']);
$cacheScope = $isDemo ? 'demo_alex' : ('real_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $childName));
$dataSignature = md5(json_encode([
    'today' => date('Y-m-d'),
    'logs' => $logs,
    'challenges' => $activeChallenges,
    'diagnostic_summary' => $diagnosticSummary,
    'preferred_model' => $preferredModel,
    'version' => 'v2_90d'
]));
$cacheFile = sys_get_temp_dir() . '/zlife_gemini_forecast_90d_' . $cacheScope . '_' . substr($dataSignature, 0, 12) . '.json';

// Clean legacy unsegregated cache if present
$legacyCache = sys_get_temp_dir() . '/zlife_gemini_forecast_30d_cache.json';
if (file_exists($legacyCache)) {
    @unlink($legacyCache);
}

if (!$forceRefresh && file_exists($cacheFile)) {
    $cacheAge = time() - filemtime($cacheFile);
    if ($cacheAge < 1800) { // 30 minutes (safe because signature changes on any log/profile edit)
        $cachedContent = file_get_contents($cacheFile);
        $cachedJson = json_decode($cachedContent, true);
        if (is_array($cachedJson) && isset($cachedJson['current_analysis']) && isset($cachedJson['mood_forecast'])) {
            if (!$isDemo && stripos($cachedJson['current_analysis'], 'Alex') !== false) {
                @unlink($cacheFile);
            } else {
                header('X-Forecast-Source: cache');
                header('X-Forecast-Model: ' . ($cachedJson['model_used'] ?? 'cached'));
                echo json_encode($cachedJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }
        }
    }
}

// 5. System prompt using 90-day (3-month) logs + clinical analytics + profile to ANALYZE (not parrot)
$challengesListStr = !empty($activeChallenges) ? implode(', ', $activeChallenges) : 'sensory sensitivity and routine transitions';
$targetDaysListStr = implode(', ', array_map(fn($d) => "{$d['day']} ({$d['date']})", $targetDays));

$systemPrompt = "You are an expert pediatric neurodivergent care specialist analyzing 90-day (3-month) longitudinal care data for {$childName} (Age {$childAge}, {$childClass}).\n"
    . "CORE ANALYTICAL DIRECTIVE:\n"
    . "1. USE (DO NOT QUOTE, COPY, OR PARROT VERBATIM) the individual's Diagnostic Summary and Active Clinical Challenges as an interpretive clinical lens to evaluate the ACTUAL 90-day (3-month) logs and recent 7-day behavioral shifts.\n"
    . "2. Highlight concrete comparisons between the LAST 7 DAYS and the 90-DAY BASELINE (sleep delta, mood shifts, overload/tension frequency, day-of-week patterns, menstrual cycle correlation if present, medications, diet/activities, sensory behaviors, and caregiver notes).\n"
    . "3. Every day in 'mood_forecast' MUST reflect the actual recent trajectory, weekday history, and clinical lens—never produce generic boilerplate text. Vary predicted moods and trigger risks logically across the 3 upcoming days ({$targetDaysListStr}).\n"
    . "4. Do NOT restate the diagnostic summary word-for-word. Instead, explain HOW those underlying neurodevelopmental traits are interacting with the recent data (e.g., sleep debt lowering sensory gating threshold, transition load elevating sympathetic tone, or specific calming tools restoring regulation).\n\n"
    . "Return EXCLUSIVELY a valid JSON object with these keys:\n"
    . "1. 'current_analysis': A focused 3-4 sentence clinical synthesis describing her current autonomic nervous system state based on the 90-day baseline vs last 7 days, interpreted through her clinical profile.\n"
    . "2. 'key_findings': An array of 2-3 concise bullet strings summarizing the strongest data-backed patterns found in the 90-day logs (e.g., sleep threshold vs overload, weekday trend, cycle sensitivity, or most effective calming support).\n"
    . "3. 'mood_forecast': An array of exactly 3 objects for {$targetDaysListStr}, each with:\n"
    . "   - 'date': ISO string YYYY-MM-DD\n"
    . "   - 'day': Day name string (e.g. 'Friday')\n"
    . "   - 'predicted_mood': Specific empathetic mood classification grounded in the data (e.g. 'Calm & Engaged', 'Sensitive / Elevated Arousal', 'Sensory Fatigue', 'High Motor Drive', 'Bright & Regulated')\n"
    . "   - 'risk_level': One of 'low', 'moderate', 'high'\n"
    . "   - 'primary_trigger_risk': Specific, non-generic trigger prediction tied to recent behaviors, sleep/cycle trends, weekday pattern, and active challenges ({$challengesListStr})\n"
    . "   - 'recommended_interventions': Array of 2 short, concrete preventive actions tailored to her logged effective supports and clinical profile.";

$clinicalContext = [
    'student_name' => $childName,
    'age' => $childAge,
    'class' => $childClass,
    'interpretive_diagnostic_context_do_not_quote_verbatim' => $diagnosticSummary,
    'active_challenges_for_interpretation' => $activeChallenges,
    'computed_90_day_analytics' => $analytics
];

$userContent = "Interpretive Clinical Lens & Computed 90-Day Analytics:\n"
    . json_encode($clinicalContext, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    . "\n\nTarget Forecast Dates: {$targetDaysListStr}\n"
    . "\n90-Day (3-Month) Longitudinal Tracking Logs (most recent first, " . count($logs) . " records):\n"
    . json_encode($logs, JSON_UNESCAPED_UNICODE);

$payload = [
    'system_instruction' => [
        'parts' => [
            ['text' => $systemPrompt]
        ]
    ],
    'contents' => [
        [
            'parts' => [
                ['text' => $userContent]
            ]
        ]
    ],
    'generationConfig' => [
        'response_mime_type' => 'application/json',
        'temperature' => 0.45
    ]
];

$payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// Model fallback cascade (put fast, verified gemini-3.5-flash-lite first to avoid >30s shared-host timeouts)
$candidateModels = array_values(array_unique(array_filter([
    $preferredModel,
    'gemini-3.5-flash-lite',
    'gemini-3.5-flash',
    'gemini-3.8-flash',
    'gemini-3-flash-preview'
])));

$forecastResult = null;
$modelUsed = null;
$fallbackReason = null;

if (empty($geminiApiKey)) {
    $fallbackReason = 'GEMINI_API_KEY is not configured in .env or server environment.';
} else {
    foreach ($candidateModels as $model) {
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($geminiApiKey);

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payloadJson);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json'
        ]);

        $rawResponse = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        if (PHP_VERSION_ID < 80500) {
            curl_close($ch);
        }

        if ($httpCode === 200 && !empty($rawResponse)) {
            $parsed = json_decode($rawResponse, true);
            $rawText = $parsed['candidates'][0]['content']['parts'][0]['text'] ?? '';
            if (!empty($rawText)) {
                $cleanText = preg_replace('/^```(?:json)?\s*/i', '', trim($rawText));
                $cleanText = preg_replace('/\s*```$/', '', $cleanText);
                $decoded = json_decode($cleanText, true);

                if (is_array($decoded) && isset($decoded['current_analysis']) && isset($decoded['mood_forecast']) && is_array($decoded['mood_forecast'])) {
                    $normalizedForecast = [];
                    foreach (array_slice(array_values($decoded['mood_forecast']), 0, 3) as $i => $item) {
                        $td = $targetDays[$i] ?? ['date' => '', 'day' => 'Day ' . ($i + 1)];
                        $normalizedForecast[] = [
                            'date' => $item['date'] ?? $td['date'],
                            'day' => $item['day'] ?? $td['day'],
                            'predicted_mood' => (string)($item['predicted_mood'] ?? 'Calm & Regulated'),
                            'risk_level' => in_array(strtolower($item['risk_level'] ?? ''), ['low', 'moderate', 'high'], true)
                                ? strtolower($item['risk_level'])
                                : 'moderate',
                            'primary_trigger_risk' => (string)($item['primary_trigger_risk'] ?? 'Monitor routine transitions and sensory load.'),
                            'recommended_interventions' => isset($item['recommended_interventions']) && is_array($item['recommended_interventions'])
                                ? array_values(array_slice(array_map('strval', $item['recommended_interventions']), 0, 3))
                                : []
                        ];
                    }

                    $forecastResult = [
                        'current_analysis' => (string)$decoded['current_analysis'],
                        'key_findings' => isset($decoded['key_findings']) && is_array($decoded['key_findings'])
                            ? array_values(array_slice(array_map('strval', $decoded['key_findings']), 0, 4))
                            : [],
                        'mood_forecast' => $normalizedForecast,
                        'active_challenges' => $activeChallenges,
                        'days_analyzed' => count($logs),
                        'period_days' => $lookbackDays,
                        'date_range' => $analytics['date_range'],
                        'key_metrics' => [
                            'avg_sleep_90d' => $analytics['avg_sleep_90d'],
                            'avg_sleep_7d' => $analytics['avg_sleep_7d'],
                            'sleep_delta' => $analytics['sleep_delta_7d_vs_90d'],
                            'recent_7d_overload_days' => $analytics['recent_7d_overload_days'],
                            'dominant_mood_90d' => $analytics['dominant_mood_90d'],
                            'dominant_mood_7d' => $analytics['dominant_mood_7d'],
                            'top_behavior' => !empty($analytics['top_sensory_behaviors_7d'])
                                ? array_key_first($analytics['top_sensory_behaviors_7d'])
                                : (!empty($analytics['top_sensory_behaviors_90d']) ? array_key_first($analytics['top_sensory_behaviors_90d']) : null),
                            'top_intervention' => !empty($analytics['top_interventions_90d'])
                                ? array_key_first($analytics['top_interventions_90d'])
                                : null,
                            'currently_menstruating' => $analytics['currently_menstruating'],
                            'current_flow' => $analytics['current_flow']
                        ],
                        'forecast_source' => 'gemini',
                        'model_used' => $model,
                        'fallback_reason' => null
                    ];
                    $modelUsed = $model;
                    break;
                }
            }
            $fallbackReason = "Model {$model} returned invalid JSON forecast structure.";
            error_log("Gemini forecast parse failed ($model): " . $fallbackReason);
        } else {
            $errJson = json_decode($rawResponse ?: '', true);
            $apiMsg = $errJson['error']['message'] ?? substr($rawResponse ?: $curlError, 0, 180);
            $fallbackReason = "Model {$model} returned HTTP {$httpCode}: {$apiMsg}";
            error_log("Gemini API call failed ($model): " . $fallbackReason);

            // Short-circuit immediately on auth/key errors — retrying other models will also fail
            if ($httpCode === 401 || $httpCode === 403) {
                $fallbackReason = "Gemini API key rejected (HTTP {$httpCode}): {$apiMsg}";
                break;
            }
        }
    }
}

// 6. Data-Driven Fallback Engine (actually reacts to 90-day logs & recent 7-day shifts!)
if (!$forecastResult) {
    $total = $analytics['days_analyzed'];
    $avgSleep90 = $analytics['avg_sleep_90d'];
    $avgSleep7 = $analytics['avg_sleep_7d'];
    $sleepDelta = $analytics['sleep_delta_7d_vs_90d'];
    $overload7 = $analytics['recent_7d_overload_days'];
    $tension7 = $analytics['recent_7d_tension_days'];
    $topBehaviors7 = array_keys($analytics['top_sensory_behaviors_7d']);
    $topBehaviors90 = array_keys($analytics['top_sensory_behaviors_90d']);
    $topInterventions = array_keys($analytics['top_interventions_90d']);
    $recentBehavior = $topBehaviors7[0] ?? ($topBehaviors90[0] ?? 'sensory sensitivity');
    $primaryIntervention = $topInterventions[0] ?? 'deep pressure compression';
    $secondaryIntervention = $topInterventions[1]
        ?? (stripos($primaryIntervention, 'earmuff') !== false ? 'deep pressure compression' : 'noise-dampening earmuffs');

    $sleepSummary = 'Sleep duration data is limited';
    if ($avgSleep90 !== null && $avgSleep7 !== null) {
        if ($sleepDelta <= -0.5) {
            $sleepSummary = "Recent 7-day sleep averaged {$avgSleep7}h (down " . abs($sleepDelta) . "h vs. the {$avgSleep90}h 90-day baseline), lowering sensory gating thresholds";
        } elseif ($sleepDelta >= 0.5) {
            $sleepSummary = "Recent 7-day sleep improved to {$avgSleep7}h (up {$sleepDelta}h vs. the {$avgSleep90}h 90-day baseline), strengthening autonomic recovery";
        } else {
            $sleepSummary = "Sleep remained steady at {$avgSleep7}h over the last 7 days (90-day baseline: {$avgSleep90}h)";
        }
    }

    $clinicalLens = !empty($analytics['clinical_flags'])
        ? implode(' and ', array_slice($analytics['clinical_flags'], 0, 2))
        : 'underlying neurodivergent sensory processing traits';

    if ($total === 0) {
        $stateText = "No care logs were found in the last 90 days yet for {$childName}. Once daily entries for sleep, mood, medications, sensory behaviors, and interventions are logged, this analysis will dynamically synthesize autonomic trends against her clinical profile.";
    } elseif ($overload7 >= 2) {
        $stateText = "Across {$total} recorded logs (90-day window), {$childName} shows elevated sympathetic arousal with {$overload7} overload days in the past week. {$sleepSummary}. Given her {$clinicalLens} and active challenges around " . implode(', ', array_slice($activeChallenges, 0, 2)) . ", recent '{$recentBehavior}' signals suggest a reduced buffering margin requiring proactive {$primaryIntervention} and {$secondaryIntervention}.";
    } elseif ($overload7 === 1 || $tension7 >= 2) {
        $stateText = "Across {$total} recorded logs (90-day window), {$childName} shows moderate autonomic variability ({$overload7} overload and {$tension7} elevated-tension days in the past 7 days). {$sleepSummary}. Viewed through her {$clinicalLens}, keeping transitions predictable and pairing {$primaryIntervention} ahead of high-stimulation periods helps sustain parasympathetic balance.";
    } else {
        $stateText = "Across {$total} recorded logs (90-day window), {$childName} shows resilient parasympathetic regulation over the past week with minimal overload events. {$sleepSummary}. Her {$clinicalLens} still warrant consistent {$primaryIntervention} during known challenge windows (" . implode(', ', array_slice($activeChallenges, 0, 2)) . ") to protect this steady baseline.";
    }

    if ($analytics['currently_menstruating']) {
        $stateText .= " Active menstrual cycle (" . ($analytics['current_flow'] ?: 'Medium') . " flow) may further amplify tactile and auditory sensitivity today.";
    }

    // Build data-backed key findings
    $keyFindings = [];
    if ($analytics['avg_sleep_on_regulated_days'] !== null && $analytics['avg_sleep_on_dysregulated_days'] !== null) {
        $keyFindings[] = "Regulated days averaged {$analytics['avg_sleep_on_regulated_days']}h sleep vs. {$analytics['avg_sleep_on_dysregulated_days']}h on dysregulated days.";
    }
    if (!empty($topBehaviors90)) {
        $keyFindings[] = "Most frequent logged sensory cue: {$topBehaviors90[0]} ({$analytics['top_sensory_behaviors_90d'][$topBehaviors90[0]]}× across {$total} logs).";
    }
    if (!empty($topInterventions)) {
        $keyFindings[] = "Most frequently applied calming support: {$topInterventions[0]} ({$analytics['top_interventions_90d'][$topInterventions[0]]}×).";
    }
    if ($analytics['cycle_dysregulation_rate_pct'] !== null && $analytics['menstruating_days_90d'] > 0) {
        $keyFindings[] = "Cycle correlation: elevated tension/overload occurred on {$analytics['cycle_dysregulation_rate_pct']}% of menstruating days ({$analytics['menstruating_days_90d']} logged).";
    }

    // Build day-specific forecast entries using actual weekday patterns + recent trend + challenges
    $moodForecast = [];
    foreach ($targetDays as $idx => $td) {
        $dow = $td['day'];
        $wp = $analytics['weekday_patterns'][$dow] ?? null;
        $dysRate = $wp['dysregulation_rate_pct'] ?? 0;
        $overRate = $wp['overload_rate_pct'] ?? 0;
        $dayBehavior = $wp['top_behaviors'][0] ?? $recentBehavior;
        $dayInterv = $wp['top_interventions'] ?? array_slice($topInterventions, 0, 2);
        if (empty($dayInterv)) {
            $dayInterv = [$primaryIntervention, $secondaryIntervention];
        } elseif (count($dayInterv) < 2) {
            $fallbackSecond = stripos($dayInterv[0], 'earmuff') !== false ? 'deep pressure compression' : 'noise-dampening earmuffs';
            if (strcasecmp($dayInterv[0], $fallbackSecond) !== 0) {
                $dayInterv[] = $fallbackSecond;
            }
        }

        // Combine weekday history + recent 7-day load + sleep deficit + cycle
        $riskScore = 0;
        if ($sleepDelta !== null && $sleepDelta <= -0.5) $riskScore += 1;
        if ($overload7 >= 2) $riskScore += 2;
        elseif ($overload7 === 1 || $tension7 >= 2) $riskScore += 1;
        if ($analytics['currently_menstruating'] && $idx <= 1) $riskScore += 1;
        if ($overRate >= 35 || $dysRate >= 50) $riskScore += 2;
        elseif ($dysRate >= 25) $riskScore += 1;

        $challengeFocus = $activeChallenges[$idx % max(1, count($activeChallenges))] ?? 'sensory load';

        if ($riskScore >= 4) {
            $predMood = ($idx === 0) ? 'Sensitive / Elevated Arousal' : 'Sensory Fatigue';
            $riskLevel = 'high';
        } elseif ($riskScore >= 2) {
            $predMood = ($idx === 1) ? 'Alert / Watch Transitions' : 'Sensitive / Calm';
            $riskLevel = 'moderate';
        } else {
            $predMood = ($dow === 'Saturday' || $dow === 'Sunday') ? 'Happy & Regulated' : 'Calm & Engaged';
            $riskLevel = 'low';
        }

        if ($wp && $wp['days_logged'] > 0) {
            $riskText = "On prior {$dow}s ({$wp['days_logged']} logged), dysregulation occurred {$dysRate}% of the time—watch '{$dayBehavior}' linked to {$challengeFocus}.";
        } else {
            $riskText = "Based on recent 7-day patterns ({$overload7} overload days) and active challenge '{$challengeFocus}', monitor '{$dayBehavior}' during transitions.";
        }

        $moodForecast[] = [
            'date' => $td['date'],
            'day' => $dow,
            'predicted_mood' => $predMood,
            'risk_level' => $riskLevel,
            'primary_trigger_risk' => $riskText,
            'recommended_interventions' => array_values(array_slice($dayInterv, 0, 2))
        ];
    }

    $forecastResult = [
        'current_analysis' => $stateText,
        'key_findings' => array_slice($keyFindings, 0, 3),
        'mood_forecast' => $moodForecast,
        'active_challenges' => $activeChallenges,
        'days_analyzed' => $total,
        'period_days' => $lookbackDays,
        'date_range' => $analytics['date_range'],
        'key_metrics' => [
            'avg_sleep_90d' => $analytics['avg_sleep_90d'],
            'avg_sleep_7d' => $analytics['avg_sleep_7d'],
            'sleep_delta' => $analytics['sleep_delta_7d_vs_90d'],
            'recent_7d_overload_days' => $analytics['recent_7d_overload_days'],
            'dominant_mood_90d' => $analytics['dominant_mood_90d'],
            'dominant_mood_7d' => $analytics['dominant_mood_7d'],
            'top_behavior' => !empty($analytics['top_sensory_behaviors_7d'])
                ? array_key_first($analytics['top_sensory_behaviors_7d'])
                : (!empty($analytics['top_sensory_behaviors_90d']) ? array_key_first($analytics['top_sensory_behaviors_90d']) : null),
            'top_intervention' => !empty($analytics['top_interventions_90d'])
                ? array_key_first($analytics['top_interventions_90d'])
                : null,
            'currently_menstruating' => $analytics['currently_menstruating'],
            'current_flow' => $analytics['current_flow']
        ],
        'forecast_source' => 'heuristic-fallback',
        'model_used' => 'data-driven-heuristic',
        'fallback_reason' => $fallbackReason
    ];

    header('X-Forecast-Source: heuristic-fallback');
    header('X-Forecast-Model: data-driven-heuristic');
} else {
    header('X-Forecast-Source: gemini');
    header('X-Forecast-Model: ' . ($modelUsed ?? 'gemini'));
    // Save live Gemini output to data-signature-scoped cache
    @file_put_contents($cacheFile, json_encode($forecastResult, JSON_UNESCAPED_UNICODE));
}

// 7. Strict JSON Output
echo json_encode($forecastResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
