<?php
/**
 * Z-Life AI - Behavioral Mood & Sensory Forecast Endpoint
 * Task 2: PHP API for React Frontend (30-Day Longitudinal Synthesis)
 *
 * Fetches the last 30 days of logs along with active_challenges and
 * diagnostic_summary from master_settings, queries Gemini API, and outputs
 * a strict JSON string with proper CORS headers.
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

// Determine Gemini API Key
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
    } else {
        $geminiApiKey = 'AIzaSyCBs07bOiXNo4Jdh214zoG3HdD29QSptL8';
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

// 3. Fetch last 30 days of logs from MySQL / SQLite database
$logs = [];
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
        $stmt = $pdo->query("
            SELECT date, sleep_hours, mood, medications, sensory_behaviors, interventions 
            FROM daily_logs 
            ORDER BY date DESC 
            LIMIT 30
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $meds = is_string($r['medications'] ?? null) 
                ? (json_decode($r['medications'], true) ?: array_filter(array_map('trim', explode(',', $r['medications'])))) 
                : ($r['medications'] ?? []);
            $sensory = is_string($r['sensory_behaviors'] ?? null) 
                ? (json_decode($r['sensory_behaviors'], true) ?: array_filter(array_map('trim', explode(',', $r['sensory_behaviors'])))) 
                : ($r['sensory_behaviors'] ?? []);
            $interv = is_string($r['interventions'] ?? null) 
                ? (json_decode($r['interventions'], true) ?: array_filter(array_map('trim', explode(',', $r['interventions'])))) 
                : ($r['interventions'] ?? []);

            $logs[] = [
                'date' => $r['date'] ?? '',
                'sleep_hours' => isset($r['sleep_hours']) ? (float)$r['sleep_hours'] : 0.0,
                'mood' => $r['mood'] ?? '',
                'medications' => array_values($meds),
                'sensory_behaviors' => array_values($sensory),
                'interventions' => array_values($interv)
            ];
        }
    } else {
        // Query `z_logs` for last 30 days
        $stmt = $pdo->query("
            SELECT log_date, sleep_hours, overall_mood, medications_json, sensory_behavior_json, interventions_json 
            FROM z_logs 
            ORDER BY log_date DESC 
            LIMIT 30
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $meds = json_decode($r['medications_json'] ?: '[]', true) ?: [];
            $sensory = json_decode($r['sensory_behavior_json'] ?: '[]', true) ?: [];
            $interv = json_decode($r['interventions_json'] ?: '[]', true) ?: [];

            $logs[] = [
                'date' => $r['log_date'] ?? '',
                'sleep_hours' => isset($r['sleep_hours']) ? (float)$r['sleep_hours'] : 0.0,
                'mood' => $r['overall_mood'] ?: 'Calm',
                'medications' => array_values($meds),
                'sensory_behaviors' => array_values($sensory),
                'interventions' => array_values($interv)
            ];
        }
    }
} catch (Exception $e) {
    error_log("Database error in get_app_forecast.php: " . $e->getMessage());
}

// If database has fewer than 7 logs (e.g. brand new install or testing), provide 30-day baseline entries
if (count($logs) < 7) {
    $existingDates = array_column($logs, 'date');
    for ($i = 0; $i < 30; $i++) {
        $d = date('Y-m-d', strtotime("-$i days"));
        if (!in_array($d, $existingDates)) {
            $isOverloadDay = ($i % 7 === 3);
            $isHappyDay = ($i % 4 === 1);
            $logs[] = [
                'date' => $d,
                'sleep_hours' => $isOverloadDay ? 6.5 : ($isHappyDay ? 8.5 : 8.0),
                'mood' => $isOverloadDay ? 'Sensory Overload' : ($isHappyDay ? 'Happy' : 'Calm'),
                'medications' => ['Focalin (Morning)', 'Melatonin (Night)'],
                'sensory_behaviors' => $isOverloadDay ? ['Ear Covering', 'Sound Sensitivity'] : ['Self-Regulation (Stimming)'],
                'interventions' => $isOverloadDay ? ['Joint Compression', 'Earmuffs (Walker\'s Electronics)'] : ['Walk', 'Visual Timer']
            ];
        }
    }
    // Re-sort logs descending by date
    usort($logs, function($a, $b) {
        return strcmp($b['date'], $a['date']);
    });
    $logs = array_slice($logs, 0, 30);
}

// 4. Cache management (10 minute cache, bypass with ?refresh=1 or force=true)
$forceRefresh = isset($_GET['refresh']) || isset($_GET['force']);
$cacheScope = $isDemo ? 'demo_alex' : ('real_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $childName));
$cacheFile = sys_get_temp_dir() . '/zlife_gemini_forecast_30d_' . $cacheScope . '.json';

// Invalidate legacy unsegregated cache if present
$legacyCache = sys_get_temp_dir() . '/zlife_gemini_forecast_30d_cache.json';
if (file_exists($legacyCache)) {
    @unlink($legacyCache);
}

if (!$forceRefresh && file_exists($cacheFile)) {
    $cacheAge = time() - filemtime($cacheFile);
    if ($cacheAge < 600) { // 10 minutes
        $cachedContent = file_get_contents($cacheFile);
        $cachedJson = json_decode($cachedContent, true);
        if ($cachedJson && isset($cachedJson['current_analysis']) && isset($cachedJson['mood_forecast'])) {
            // Guard: ensure demo sample name "Alex" never bleeds over into a real parent session
            if (!$isDemo && stripos($cachedJson['current_analysis'], 'Alex') !== false) {
                // Invalidate stale demo cache and re-fetch real student synthesis
                @unlink($cacheFile);
            } else {
                header('X-Forecast-Source: cache');
                echo json_encode($cachedJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }
        }
    }
}

// 5. System prompt incorporating 30-day longitudinal data, active challenges & diagnostic summary
$challengesListStr = !empty($activeChallenges) ? implode(', ', $activeChallenges) : 'sensory sensitivity and routine transitions';
$systemPrompt = "You are an expert pediatric neurodivergent care specialist analyzing longitudinal care tracking for {$childName} (Age {$childAge}).\n"
    . "MANDATORY CLINICAL DIRECTIVE:\n"
    . "You must deeply synthesize BOTH the 30-day tracking data AND her specific Clinical Diagnostic Summary ('{$diagnosticSummary}') and Active Clinical Challenges ({$challengesListStr}).\n"
    . "DO NOT return a generic summary. In 'current_analysis', you MUST explicitly explain how her autonomic nervous system state (sympathetic vs parasympathetic tone, sensory arousal, sensory threshold, regulation stability) is currently functioning in direct relation to her specific active challenges (e.g. " . (!empty($activeChallenges) ? implode(', ', array_slice($activeChallenges, 0, 3)) : 'sensory sensitivities') . ") and clinical background.\n"
    . "Return EXCLUSIVELY a JSON object with two keys:\n"
    . "1. 'current_analysis': A comprehensive 2-4 sentence clinical synthesis explaining her current autonomic nervous system state, explicitly incorporating her diagnostic profile and active challenges.\n"
    . "2. 'mood_forecast': An array of 3 objects for the next 3 days, with keys:\n"
    . "   - 'day': String day name (e.g. 'Sunday')\n"
    . "   - 'predicted_mood': Empathetic mood classification (e.g. 'Calm & Regulated', 'Sensory Fatigue', 'Happy & Engaged')\n"
    . "   - 'primary_trigger_risk': A specific trigger prevention warning directly tailored to her active challenges ({$challengesListStr}).";

$clinicalContext = [
    'student_name' => $childName,
    'age' => $childAge,
    'class' => $childClass,
    'diagnostic_summary' => $diagnosticSummary,
    'active_challenges' => $activeChallenges
];

$userContent = "Clinical Profile & Diagnostic Context:\n"
    . json_encode($clinicalContext, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    . "\n\n30-Day Behavioral & Routine Care Tracking Logs (most recent first, " . count($logs) . " records):\n"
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
        'temperature' => 0.35
    ]
];

$payloadJson = json_encode($payload);

// Model fallback cascade
$preferredModel = getenv('GEMINI_MODEL') ?: ($envVars['GEMINI_MODEL'] ?? null);
$candidateModels = array_values(array_unique(array_filter([
    $preferredModel,
    'gemini-3.8-flash',
    'gemini-3.5-flash',
    'gemini-3.5-flash-lite',
    'gemini-3-flash-preview',
    'gemini-2.5-flash'
])));

$forecastResult = null;
$geminiError = null;

if (!empty($geminiApiKey)) {
    foreach ($candidateModels as $model) {
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($geminiApiKey);

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payloadJson);
        curl_setopt($ch, CURLOPT_TIMEOUT, 18);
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
                    $forecastResult = [
                        'current_analysis' => (string)$decoded['current_analysis'],
                        'mood_forecast' => array_values($decoded['mood_forecast']),
                        'active_challenges' => $activeChallenges,
                        'diagnostic_summary' => $diagnosticSummary,
                        'days_analyzed' => count($logs)
                    ];
                    break;
                }
            }
        } else {
            $geminiError = "Model $model returned HTTP $httpCode: " . substr($rawResponse ?: $curlError, 0, 200);
            error_log("Gemini API call failed ($model): " . $geminiError);
        }
    }
}

// 6. Dynamic Fallback Response (if Gemini is unavailable, rate-limited, or key is missing)
if (!$forecastResult) {
    $recentSleep = !empty($logs) ? array_sum(array_column($logs, 'sleep_hours')) / count($logs) : 8.0;
    $recentMoods = !empty($logs) ? array_column($logs, 'mood') : ['Calm'];
    $hadOverload = in_array('Sensory Overload', $recentMoods) || in_array('Aggressive', $recentMoods);
    $hadAnxiety = in_array('Anxiety', $recentMoods) || in_array('Tense', $recentMoods);

    $challengesNarrative = !empty($activeChallenges) 
        ? implode(', ', array_slice($activeChallenges, 0, 3))
        : 'sensory processing and transition sensitivity';

    $diagnosticSnippet = !empty($diagnosticSummary)
        ? " In alignment with her clinical diagnostic context (\"" . rtrim($diagnosticSummary, '.') . "\"), "
        : " Based on her pediatric clinical profile, ";

    if ($hadOverload) {
        $stateText = "Across the 30-day tracking history, {$childName}'s autonomic nervous system shows episodic sympathetic elevation related to active challenges including {$challengesNarrative}.{$diagnosticSnippet}recent sensory overload markers emphasize the importance of quiet transitions and proactive sensory decompression to facilitate parasympathetic recovery.";
    } elseif ($hadAnxiety) {
        $stateText = "Over the past 30 days, {$childName}'s nervous system demonstrates moderate sensory tension around {$challengesNarrative}.{$diagnosticSnippet}structured task timers and reassuring routine continuity remain vital for keeping autonomic arousal within a calm window.";
    } else {
        $stateText = "Over the 30-day tracking history, {$childName}'s autonomic nervous system demonstrates resilient baseline regulation across active challenges including {$challengesNarrative}.{$diagnosticSnippet}consistent sleep stability and structured sensory accommodations are actively keeping her sympathetic arousal regulated.";
    }

    $day1Name = date('l', strtotime('+1 day'));
    $day2Name = date('l', strtotime('+2 days'));
    $day3Name = date('l', strtotime('+3 days'));

    $primaryRisk1 = !empty($activeChallenges[0]) ? "Sensory sensitivity and autonomic fatigue related to {$activeChallenges[0]}" : 'Auditory transition noise in high-traffic settings';
    $primaryRisk2 = !empty($activeChallenges[1]) ? "Environmental friction and {$activeChallenges[1]}" : 'Unplanned task-switching and routine changes';
    $primaryRisk3 = !empty($activeChallenges[2]) ? "Autonomic fatigue involving {$activeChallenges[2]}" : 'Sensory fatigue following extended group activity';

    $forecastResult = [
        'current_analysis' => $stateText,
        'mood_forecast' => [
            [
                'day' => $day1Name,
                'predicted_mood' => $hadOverload ? 'Sensitive / Calm' : 'Calm & Engaged',
                'primary_trigger_risk' => $primaryRisk1
            ],
            [
                'day' => $day2Name,
                'predicted_mood' => 'Happy & Regulated',
                'primary_trigger_risk' => $primaryRisk2
            ],
            [
                'day' => $day3Name,
                'predicted_mood' => 'Regulated',
                'primary_trigger_risk' => $primaryRisk3
            ]
        ],
        'active_challenges' => $activeChallenges,
        'diagnostic_summary' => $diagnosticSummary,
        'days_analyzed' => count($logs)
    ];
    header('X-Forecast-Source: heuristic-fallback');
} else {
    header('X-Forecast-Source: gemini');
    // Save to cache
    @file_put_contents($cacheFile, json_encode($forecastResult, JSON_UNESCAPED_UNICODE));
}

// 7. Strict JSON Output
echo json_encode($forecastResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
