<?php
/**
 * Z-Life AI - Daily Behavioral & Autonomic Forecast Cron Job
 * Task 1: The AI Email Automation (PHP CLI / Cron Job)
 *
 * Runs daily via cron (or secure HTTP endpoint) to:
 * 1. Fetch 30-day longitudinal care logs (sleep, mood, medications, sensory behaviors, interventions).
 * 2. Incorporate active clinical challenges & diagnostic profile summary from master_settings.
 * 3. Query Gemini API to generate a 2-paragraph autonomic state analysis + tomorrow's mood & hyperactivity risk prediction formatted as clean HTML.
 * 4. Send responsive HTML email to parents via PHPMailer / SmtpMailer.
 * 5. Save rendered HTML preview to cron/preview_ai_forecast_email.html.
 *
 * Hostinger Cron Command:
 * /usr/bin/php /home/u764747485/domains/zeehash.com/public_html/zeba/cron/daily_forecast_cron.php >> /home/u764747485/domains/zeehash.com/public_html/zeba/cron/cron_forecast.log 2>&1
 *
 * Secure HTTP Trigger:
 * https://zeba.zeehash.com/cron/daily_forecast_cron.php?token=zeehash_care_cron_2026
 */

// Load cron configuration and master database
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/SmtpMailer.php';

// Execution context & security
$isCli = (php_sapi_name() === 'cli');
$passedToken = $_GET['token'] ?? '';
$isForce = isset($_GET['force']) || (isset($argv) && in_array('--force', $argv));
$isTest = isset($_GET['test']) || (isset($argv) && in_array('--test', $argv));
$isPreviewOnly = isset($_GET['preview']) || (isset($argv) && in_array('--preview', $argv));

// Verify authorization if triggered via HTTP
if (!$isCli && $passedToken !== CRON_SECURITY_TOKEN) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Forbidden. Invalid or missing security token.']);
    exit;
}

// Log helper
function forecast_cron_log($msg) {
    $timestamp = date('Y-m-d H:i:s T');
    echo "[{$timestamp}] {$msg}\n";
}

forecast_cron_log("=== Z-Life AI Daily Forecast Email Automation Started ===");

// 1. Load Environment Variables (.env, .env.deploy) for Gemini API Key
function cron_load_env($filePath) {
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

$rootDir = dirname(__DIR__);
$envFiles = [
    $rootDir . '/.env',
    $rootDir . '/.env.deploy',
    $rootDir . '/.env.local'
];
$envVars = [];
foreach ($envFiles as $ef) {
    if (file_exists($ef)) {
        $envVars = array_merge($envVars, cron_load_env($ef));
    }
}

// Determine Gemini API Key (never hardcode keys in source files)
$geminiApiKey = getenv('GEMINI_API_KEY')
    ?: getenv('G_API_KEY')
    ?: ($envVars['GEMINI_API_KEY'] ?? ($envVars['G_API_KEY'] ?? ''));

if (empty($geminiApiKey)) {
    if (defined('GEMINI_API_KEY')) {
        $geminiApiKey = GEMINI_API_KEY;
    } elseif (defined('G_API_KEY')) {
        $geminiApiKey = G_API_KEY;
    }
}

// 2. Fetch Master Settings & Parent Recipients
$pdo = get_db_connection();
$settings = get_master_settings($pdo);

$childName = !empty($settings['z_name']) ? trim($settings['z_name']) : 'Zeba';
$childAge = !empty($settings['z_age']) ? (int)$settings['z_age'] : 17;
$childClass = !empty($settings['z_class']) ? trim($settings['z_class']) : 'Grade 11';
$activeChallenges = (!empty($settings['active_challenges']) && is_array($settings['active_challenges']))
    ? $settings['active_challenges']
    : ['Auditory Sensitivity', 'Sensory Overload', 'Transitions & Routine Changes', 'Emotional Regulation'];
$diagnosticSummary = !empty($settings['diagnostic_summary'])
    ? $settings['diagnostic_summary']
    : 'Level 2 Autism Spectrum Disorder (ASD) and ADHD Combined Type. Highly responsive to deep pressure compression, calm sensory pacing, noise-dampening earmuffs, and predictable visual task timers.';

$email1 = trim($settings['parent_email_1'] ?? '');
$email2 = trim($settings['parent_email_2'] ?? '');

$recipients = [];
if ($email1 && filter_var($email1, FILTER_VALIDATE_EMAIL)) $recipients[] = $email1;
if ($email2 && filter_var($email2, FILTER_VALIDATE_EMAIL) && !in_array($email2, $recipients)) $recipients[] = $email2;

if (empty($recipients)) {
    forecast_cron_log("[NOTICE] No parent email addresses found in master_settings.");
    if ($isTest || $isPreviewOnly) {
        $recipients = ['parent-preview@zeehash.com'];
        forecast_cron_log("[TEST MODE] Using fallback recipient: " . implode(', ', $recipients));
    } else {
        forecast_cron_log("[EXIT] Add parent email address via Admin Configuration > Profile.");
        exit(0);
    }
}

$today = date('Y-m-d');
$dedupLockFile = __DIR__ . '/.last_ai_forecast_sent.json';

// Deduplication check (unless forced or previewing)
if (file_exists($dedupLockFile) && !$isForce && !$isTest && !$isPreviewOnly) {
    $lockData = json_decode(@file_get_contents($dedupLockFile), true);
    if (isset($lockData['last_date']) && $lockData['last_date'] === $today) {
        forecast_cron_log("[INFO] AI Forecast email has already been sent for today ({$today}). Use --force or ?force=1 to re-send.");
        exit(0);
    }
}

// 3. Fetch Last 90 Days (3 Months) of Logs
$cutoffDate = date('Y-m-d', strtotime('-90 days'));
$logs = [];
try {
    $hasDailyLogs = false;
    try {
        $checkStmt = $pdo->query("SELECT 1 FROM daily_logs LIMIT 1");
        $hasDailyLogs = ($checkStmt !== false);
    } catch (Exception $e) {
        $hasDailyLogs = false;
    }

    if ($hasDailyLogs) {
        $stmt = $pdo->prepare("
            SELECT `date`, `sleep_hours`, `mood`, `medications`, `sensory_behaviors`, `interventions`
            FROM `daily_logs`
            WHERE `date` >= ?
            ORDER BY `date` DESC
            LIMIT 180
        ");
        $stmt->execute([$cutoffDate]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $logs[] = [
                'date' => $row['date'] ?? '',
                'sleep_hours' => isset($row['sleep_hours']) ? (float)$row['sleep_hours'] : 0,
                'overall_mood' => $row['mood'] ?? 'Calm',
                'is_menstruating' => false,
                'flow_intensity' => null,
                'medications' => is_string($row['medications']) ? (json_decode($row['medications'], true) ?: [$row['medications']]) : ($row['medications'] ?? []),
                'sensory_behaviors' => is_string($row['sensory_behaviors']) ? (json_decode($row['sensory_behaviors'], true) ?: [$row['sensory_behaviors']]) : ($row['sensory_behaviors'] ?? []),
                'interventions' => is_string($row['interventions']) ? (json_decode($row['interventions'], true) ?: [$row['interventions']]) : ($row['interventions'] ?? []),
                'activities' => [],
                'food' => [],
                'notes' => ''
            ];
        }
    }

    // Check z_logs table
    if (empty($logs)) {
        try {
            $stmt = $pdo->prepare("
                SELECT `log_date` as `date`, `sleep_hours`, `overall_mood`, `is_menstruating`, `flow_intensity`,
                       `medications_json`, `sensory_behavior_json`, `interventions_json`,
                       `activities_json`, `food_json`, `notes`
                FROM `z_logs`
                WHERE `log_date` >= ?
                ORDER BY `log_date` DESC
                LIMIT 180
            ");
            $stmt->execute([$cutoffDate]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($rows)) {
                $stmt = $pdo->query("
                    SELECT `log_date` as `date`, `sleep_hours`, `overall_mood`, `is_menstruating`, `flow_intensity`,
                           `medications_json`, `sensory_behavior_json`, `interventions_json`,
                           `activities_json`, `food_json`, `notes`
                    FROM `z_logs`
                    ORDER BY `log_date` DESC
                    LIMIT 120
                ");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            foreach ($rows as $row) {
                $logs[] = [
                    'date' => $row['date'] ?? '',
                    'sleep_hours' => isset($row['sleep_hours']) ? (float)$row['sleep_hours'] : 0,
                    'overall_mood' => $row['overall_mood'] ?? '',
                    'is_menstruating' => !empty($row['is_menstruating']),
                    'flow_intensity' => !empty($row['is_menstruating']) ? ($row['flow_intensity'] ?: 'Medium') : null,
                    'medications' => json_decode($row['medications_json'] ?: '[]', true) ?: [],
                    'sensory_behaviors' => json_decode($row['sensory_behavior_json'] ?: '[]', true) ?: [],
                    'interventions' => json_decode($row['interventions_json'] ?: '[]', true) ?: [],
                    'activities' => json_decode($row['activities_json'] ?: '[]', true) ?: [],
                    'food' => json_decode($row['food_json'] ?: '[]', true) ?: [],
                    'notes' => mb_substr(trim($row['notes'] ?? ''), 0, 220)
                ];
            }
        } catch (Exception $e) {
            forecast_cron_log("[WARN] Could not query z_logs: " . $e->getMessage());
        }
    }

    usort($logs, function($a, $b) {
        return strcmp($b['date'], $a['date']);
    });
} catch (Exception $e) {
    forecast_cron_log("[ERROR] Database log fetch error: " . $e->getMessage());
}

$daysAnalyzed = count($logs);
forecast_cron_log("Fetched {$daysAnalyzed} days (90-day / 3-month window) of care logs for {$childName} (Age {$childAge}).");

// 4. Query Gemini API for 2-Paragraph Summary & Predictions
$challengesListStr = !empty($activeChallenges) ? implode(', ', $activeChallenges) : 'sensory sensitivity and routine transitions';
$systemPrompt = "You are an expert pediatric neurodivergent care specialist analyzing 90-day (3-month) behavioral tracking logs for {$childName} (Age {$childAge}).\n"
    . "CORE ANALYTICAL DIRECTIVE:\n"
    . "USE (do NOT repeat or quote verbatim) her Diagnostic Summary and Active Clinical Challenges as an interpretive lens to analyze BOTH the 90-day baseline and the most recent 7-day behavioral shifts (sleep delta, overload days, menstrual cycle phase, diet/activities, sensory cues, effective calming tools, and notes).\n"
    . "1. Paragraph 1 (Autonomic Nervous System State): Explain how her autonomic nervous system is currently functioning by comparing the last 7 days against the 90-day trajectory through the lens of her neurodevelopmental profile and active challenges ({$challengesListStr}). Do not quote her diagnostic text back word-for-word.\n"
    . "2. Paragraph 2 (Tomorrow's Forecast & Prevention): Predict her likely mood and dysregulation risk for tomorrow based on recent shifts and weekday patterns, with concrete trigger prevention steps tied to her logged effective interventions.\n"
    . "Format the response as clean semantic HTML using <p>, <strong>, and inline styling tags. Do NOT wrap in markdown code blocks or html backticks.";

$clinicalContext = [
    'student_name' => $childName,
    'age' => $childAge,
    'class' => $childClass,
    'interpretive_diagnostic_context_do_not_quote_verbatim' => $diagnosticSummary,
    'active_challenges_for_interpretation' => $activeChallenges
];

$userContent = "Interpretive Clinical Lens (use to analyze, do not quote verbatim):\n"
    . json_encode($clinicalContext, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    . "\n\n90-Day (3-Month) Behavioral & Routine Care Tracking Logs (most recent first, {$daysAnalyzed} records):\n"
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
        'temperature' => 0.25,
        'maxOutputTokens' => 1200
    ]
];

$payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$preferredModel = getenv('GEMINI_MODEL') ?: ($envVars['GEMINI_MODEL'] ?? null);
$candidateModels = array_values(array_unique(array_filter([
    $preferredModel,
    'gemini-3.5-flash-lite',
    'gemini-3.5-flash',
    'gemini-3.8-flash',
    'gemini-3-flash-preview'
])));

$aiHtmlContent = '';
$modelUsed = '';

if (!empty($geminiApiKey)) {
    forecast_cron_log("Connecting to Gemini API...");
    foreach ($candidateModels as $model) {
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($geminiApiKey);

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payloadJson);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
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
                // Strip markdown html codeblocks if model included them
                $cleanHtml = preg_replace('/^```(?:html)?\s*/i', '', trim($rawText));
                $cleanHtml = preg_replace('/\s*```$/', '', $cleanHtml);
                $aiHtmlContent = trim($cleanHtml);
                $modelUsed = $model;
                forecast_cron_log("✔ Successfully generated AI synthesis via {$model}.");
                break;
            }
        } else {
            forecast_cron_log("[WARN] Model {$model} returned HTTP {$httpCode}: " . substr($rawResponse ?: $curlError, 0, 150));
            if ($httpCode === 401 || $httpCode === 403) {
                forecast_cron_log("[ERROR] Gemini API key rejected (HTTP {$httpCode}). Stopping fallback retries.");
                break;
            }
        }
    }
}

// Data-driven fallback narrative if API is unreachable or key is invalid
if (empty($aiHtmlContent)) {
    forecast_cron_log("[NOTICE] Using data-driven clinical heuristic fallback synthesis.");
    $recent7 = array_slice($logs, 0, 7);
    $sleepAll = array_filter(array_column($logs, 'sleep_hours'), fn($v) => $v > 0);
    $sleep7 = array_filter(array_column($recent7, 'sleep_hours'), fn($v) => $v > 0);
    $avg90 = !empty($sleepAll) ? round(array_sum($sleepAll) / count($sleepAll), 1) : null;
    $avg7 = !empty($sleep7) ? round(array_sum($sleep7) / count($sleep7), 1) : null;
    $overload7 = count(array_filter($recent7, fn($l) => in_array($l['overall_mood'] ?? '', ['Sensory Overload', 'Aggressive'], true)));
    $topChallenges = !empty($activeChallenges) ? implode(', ', array_slice($activeChallenges, 0, 3)) : 'sensory sensitivity';
    $sleepText = ($avg90 !== null && $avg7 !== null)
        ? "Recent 7-day sleep averaged <strong>{$avg7}h</strong> compared with her 90-day baseline of <strong>{$avg90}h</strong>."
        : "Sleep history is still accumulating across the 90-day window.";
    $stateLabel = $overload7 >= 2 ? 'elevated sympathetic arousal' : ($overload7 === 1 ? 'moderate autonomic variability' : 'steady parasympathetic baseline');
    $tomorrowMood = $overload7 >= 2 ? 'Sensitive / Elevated Arousal' : ($overload7 === 1 ? 'Sensitive / Calm' : 'Calm & Regulated');

    $aiHtmlContent = "<p>Across <strong>{$daysAnalyzed}</strong> logged days in the 90-day trajectory, <strong>{$childName}</strong> demonstrates <strong>{$stateLabel}</strong> ({$overload7} overload days in the last 7 days). {$sleepText} Interpreted alongside her active challenges (<strong>" . htmlspecialchars($topChallenges) . "</strong>), proactive sensory pacing and consistent calming supports remain key to maintaining regulation.</p>"
        . "<p><strong>Tomorrow's Prediction:</strong> Likely disposition is <strong>{$tomorrowMood}</strong>. Focus on early transition cues, reduced auditory load, and maintaining restorative sleep hygiene.</p>";
    $modelUsed = 'Data-Driven Heuristic Engine (Gemini Offline)';
}

// 5. Construct Beautiful Pediatric HTML Email Template
function render_ai_forecast_email(array $params): string {
    $childName = htmlspecialchars($params['child_name']);
    $childAge = (int)$params['child_age'];
    $daysAnalyzed = (int)$params['days_analyzed'];
    $dateFormatted = htmlspecialchars($params['date_formatted']);
    $appUrl = htmlspecialchars($params['app_url']);
    $aiHtml = $params['ai_html'];
    $activeChallenges = $params['active_challenges'];
    $diagnosticSummary = htmlspecialchars($params['diagnostic_summary']);
    $modelUsed = htmlspecialchars($params['model_used']);

    $challengesPills = '';
    foreach ($activeChallenges as $challenge) {
        $challengesPills .= '<span style="display: inline-block; background-color: #ede9fe; color: #5b21b6; border: 1px solid #ddd6fe; border-radius: 999px; padding: 4px 10px; font-size: 11px; font-weight: 700; margin: 3px 4px 3px 0;">' . htmlspecialchars($challenge) . '</span>';
    }

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Z-Life AI Care Forecast for {$childName}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f8fafc; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1e293b; line-height: 1.6;">

  <table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f8fafc; padding: 24px 12px;">
    <tr>
      <td align="center">
        <!-- Container Card -->
        <table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 620px; background-color: #ffffff; border-radius: 20px; overflow: hidden; box-shadow: 0 10px 25px rgba(99, 102, 241, 0.08); border: 1.5px solid #e2e8f0;">

          <!-- 1. Header Banner -->
          <tr>
            <td style="background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 50%, #9333ea 100%); padding: 32px 28px; text-align: center; color: #ffffff;">
              <table width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr>
                  <td align="center">
                    <div style="display: inline-block; background: rgba(255, 255, 255, 0.2); backdrop-filter: blur(8px); padding: 5px 14px; border-radius: 999px; font-size: 12px; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; margin-bottom: 12px; border: 1px solid rgba(255, 255, 255, 0.3);">
                      ✨ AI Care Intelligence Forecast
                    </div>
                    <h1 style="margin: 0 0 6px 0; font-size: 24px; font-weight: 800; letter-spacing: -0.02em; color: #ffffff;">
                      {$childName}'s Daily Autonomic Synthesis
                    </h1>
                    <p style="margin: 0; font-size: 13px; color: #e0e7ff; font-weight: 500;">
                      {$dateFormatted} • Based on {$daysAnalyzed}-Day Care Trajectory
                    </p>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- 2. Profile & Diagnostic Context Pill -->
          <tr>
            <td style="padding: 22px 28px 10px 28px; background-color: #faf5ff; border-bottom: 1px solid #f3e8ff;">
              <table width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr>
                  <td>
                    <div style="font-size: 11px; font-weight: 800; color: #6d28d9; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 6px;">
                      Active Clinical Profile & Known Triggers
                    </div>
                    <div style="margin-bottom: 8px;">
                      {$challengesPills}
                    </div>
                    <div style="font-size: 12px; color: #475569; font-style: italic; background-color: #ffffff; padding: 10px 14px; border-radius: 10px; border: 1px solid #e9d5ff; line-height: 1.5;">
                      "{$diagnosticSummary}"
                    </div>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- 3. AI Autonomic Analysis & Tomorrow Prediction -->
          <tr>
            <td style="padding: 28px 28px 20px 28px;">
              <table width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr>
                  <td>
                    <div style="display: flex; align-items: center; margin-bottom: 16px;">
                      <h2 style="margin: 0; font-size: 16px; font-weight: 800; color: #1e1b4b; text-transform: uppercase; letter-spacing: 0.03em;">
                        🧠 Nervous System State & Tomorrow's Outlook
                      </h2>
                    </div>

                    <!-- Highlighted Synthesis Box -->
                    <div style="background-color: #fdf4ff; border-left: 4px solid #a855f7; border-radius: 12px; padding: 20px 22px; font-size: 14.5px; line-height: 1.75; color: #334155; margin-bottom: 22px; border-top: 1px solid #fae8ff; border-right: 1px solid #fae8ff; border-bottom: 1px solid #fae8ff;">
                      {$aiHtml}
                    </div>

                    <!-- Action Guidance Box -->
                    <table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 12px; padding: 16px 18px; margin-bottom: 26px;">
                      <tr>
                        <td>
                          <div style="font-size: 13px; font-weight: 800; color: #166534; margin-bottom: 4px;">
                            💡 Care Recommendation for Tomorrow
                          </div>
                          <div style="font-size: 12.5px; color: #15803d; line-height: 1.5;">
                            Keep visual schedules prominent, ensure morning joint compressions are administered early, and keep noise-dampening earmuffs accessible during school and outdoor transitions.
                          </div>
                        </td>
                      </tr>
                    </table>

                    <!-- Call to Action Button -->
                    <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top: 10px;">
                      <tr>
                        <td align="center">
                          <a href="{$appUrl}" target="_blank" style="display: inline-block; background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); color: #ffffff; text-decoration: none; font-weight: 800; font-size: 14px; padding: 14px 28px; border-radius: 999px; box-shadow: 0 4px 14px rgba(79, 70, 229, 0.35); text-align: center;">
                            Open Z-Life Daily Tracker →
                          </a>
                        </td>
                      </tr>
                    </table>

                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- 4. Footer -->
          <tr>
            <td style="padding: 20px 28px 24px 28px; background-color: #f8fafc; border-top: 1.5px solid #e2e8f0; text-align: center; color: #94a3b8; font-size: 11.5px;">
              <p style="margin: 0 0 6px 0;">
                Generated by <strong>Z-Life AI ({$modelUsed})</strong> • Longitudinal Neurodivergent Care Intelligence
              </p>
              <p style="margin: 0;">
                ZeeHash Autism Care Support • Confidential Care Notification for {$childName}'s Family
              </p>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>

</body>
</html>
HTML;
}

$htmlBody = render_ai_forecast_email([
    'child_name' => $childName,
    'child_age' => $childAge,
    'days_analyzed' => $daysAnalyzed,
    'date_formatted' => date('l, F j, Y'),
    'app_url' => APP_URL,
    'ai_html' => $aiHtmlContent,
    'active_challenges' => $activeChallenges,
    'diagnostic_summary' => $diagnosticSummary,
    'model_used' => $modelUsed
]);

// 6. Save Local HTML Preview File for Inspection
$previewFile = __DIR__ . '/preview_ai_forecast_email.html';
file_put_contents($previewFile, $htmlBody);
forecast_cron_log("✔ Saved rendered AI email preview to: {$previewFile}");

if ($isPreviewOnly) {
    forecast_cron_log("[PREVIEW MODE] Email generated and saved. Skipping SMTP transmission.");
    exit(0);
}

// 7. Send Email via PHPMailer / SmtpMailer
$emailSubject = "🧠 {$childName}'s Daily AI Care Forecast & Tomorrow Outlook (" . date('M j') . ")";
$sentSuccessfully = false;

// Check if PHPMailer is available in environment
if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
    forecast_cron_log("PHPMailer detected. Initializing PHPMailer...");
    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = CRON_SMTP_HOST;
        $mail->Port = CRON_SMTP_PORT;
        $mail->SMTPSecure = (CRON_SMTP_PORT === 465) ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->SMTPAuth = true;
        $mail->Username = CRON_SMTP_USER;
        $mail->Password = CRON_SMTP_PASS;
        $mail->setFrom(CRON_FROM_EMAIL, CRON_FROM_NAME);

        foreach ($recipients as $recipient) {
            $mail->addAddress($recipient);
        }

        $mail->isHTML(true);
        $mail->Subject = $emailSubject;
        $mail->Body = $htmlBody;
        $mail->AltBody = strip_tags($aiHtmlContent);

        $sentSuccessfully = $mail->send();
        forecast_cron_log("✔ Email dispatched via PHPMailer.");
    } catch (Exception $e) {
        forecast_cron_log("[WARN] PHPMailer encountered error: " . $e->getMessage());
    }
}

// If PHPMailer is not installed or failed, use built-in Hostinger SmtpMailer
if (!$sentSuccessfully) {
    forecast_cron_log("Using built-in Hostinger SSL SmtpMailer (" . CRON_SMTP_HOST . ":" . CRON_SMTP_PORT . ")...");
    $mailer = new SmtpMailer(
        CRON_SMTP_HOST,
        CRON_SMTP_PORT,
        CRON_SMTP_SECURE,
        CRON_SMTP_USER,
        CRON_SMTP_PASS
    );

    $sentSuccessfully = $mailer->send(
        $recipients,
        $emailSubject,
        $htmlBody,
        CRON_FROM_EMAIL,
        CRON_FROM_NAME
    );

    if (!$sentSuccessfully) {
        forecast_cron_log("[NOTICE] SmtpMailer notes:");
        foreach ($mailer->getDebugLog() as $entry) {
            forecast_cron_log("   {$entry}");
        }
    }
}

// Fallback to PHP native mail() if SMTP password is placeholder
if (!$sentSuccessfully && function_exists('mail') && ($isForce || !$isCli)) {
    forecast_cron_log("Attempting fallback via PHP native mail()...");
    $headers = [
        'MIME-Version: 1.0',
        'Content-type: text/html; charset=utf-8',
        'From: ' . CRON_FROM_NAME . ' <' . CRON_FROM_EMAIL . '>',
        'Reply-To: ' . CRON_FROM_EMAIL,
        'X-Mailer: PHP/' . phpversion()
    ];
    $to = implode(', ', $recipients);
    $sentSuccessfully = @mail($to, $emailSubject, $htmlBody, implode("\r\n", $headers));
    if ($sentSuccessfully) {
        forecast_cron_log("✔ Email dispatched via PHP native mail() fallback.");
    }
}

// 8. Log Result & Record Deduplication Lock
if ($sentSuccessfully) {
    forecast_cron_log("[SUCCESS] AI Forecast email dispatched to: " . implode(', ', $recipients));
    file_put_contents($dedupLockFile, json_encode([
        'last_date' => $today,
        'timestamp' => date('c'),
        'recipients' => $recipients,
        'model' => $modelUsed
    ], JSON_PRETTY_PRINT));
} else {
    forecast_cron_log("[INFO] AI Forecast successfully generated. Note: Set Hostinger SMTP password in cron/.smtp_pass.php to deliver live emails.");
}

forecast_cron_log("=== Z-Life AI Daily Forecast Email Automation Finished ===");
