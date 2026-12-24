<?php
// Website enquiry form: validates the input, then sends it through Microsoft Graph.
declare(strict_types=1);
ini_set('display_errors', '0');

function finish(int $code, bool $ok, string $text): never {
    http_response_code($code);
    header('Cache-Control: no-store');
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => $ok, 'message' => $text]);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><meta name="viewport" content="width=device-width"><title>Enquiry</title><p>' . htmlspecialchars($text) . '</p><p><a href="/">Back to the website</a></p>';
    }
    exit;
}

function post(string $url, string $body, array $headers): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 10]);
    $r = curl_exec($c);
    return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), is_string($r) ? $r : ''];
}

const SORRY = 'We could not send your enquiry just now. Please call +91 89770 37306 or email sreelatha@nigunsolutions.com.';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); finish(405, false, 'Please use the enquiry form.'); }

$file = dirname(__DIR__) . '/nigun-mail-config.php';   // one level above the web root
if (!is_file($file) || !function_exists('curl_init')) { error_log('enquiry: config file or PHP curl is missing'); finish(503, false, SORRY); }
$cfg = require $file;

// Only accept posts that come from this website.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && !in_array($origin, $cfg['allowed_origins'], true)) finish(403, false, 'Please use the form on our website.');

$get = function (string $k, int $max, bool $line = true): string {
    $v = $_POST[$k] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = $line ? preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v) : preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $v);
    return trim(mb_substr($v, 0, $max));
};
if ($get('website', 50) !== '') finish(200, true, 'Thank you.');   // hidden field: only bots fill it

$name = $get('name', 100); $company = $get('company', 120); $email = $get('email', 160);
$phone = $get('phone', 30); $topic = $get('topic', 60); $message = $get('message', 4000, false);
if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[0-9+()\-\s]{6,30}$/', $phone))
    finish(422, false, 'Please check your name, email and phone number.');

// At most 5 enquiries an hour from one address.
$log = sys_get_temp_dir() . '/enq_' . hash('sha256', __DIR__ . ($_SERVER['REMOTE_ADDR'] ?? ''));
$h = fopen($log, 'c+');
if ($h && flock($h, LOCK_EX)) {
    $hits = array_filter(explode("\n", stream_get_contents($h)), fn($t) => (int) $t > time() - 3600);
    if (count($hits) >= 5) finish(429, false, 'Too many enquiries. Please call +91 89770 37306.');
    $hits[] = time(); ftruncate($h, 0); rewind($h); fwrite($h, implode("\n", $hits)); fclose($h);
}

[$code, $body] = post($cfg['token_url'] ?? "https://login.microsoftonline.com/{$cfg['tenant_id']}/oauth2/v2.0/token",
    http_build_query(['client_id' => $cfg['client_id'], 'client_secret' => $cfg['client_secret'],
        'scope' => 'https://graph.microsoft.com/.default', 'grant_type' => 'client_credentials']),
    ['Content-Type: application/x-www-form-urlencoded']);
$token = json_decode($body, true)['access_token'] ?? '';
if ($code !== 200 || $token === '') { error_log("enquiry: token request failed, HTTP $code " . (json_decode($body, true)['error'] ?? '')); finish(502, false, SORRY); }

$text = "Name: $name\nCompany: $company\nEmail: $email\nPhone: $phone\nTo discuss: $topic\n\n$message\n\n--\nSent from the website enquiry form";
$mail = ['message' => ['subject' => "Website enquiry: $topic, from $name", 'body' => ['contentType' => 'Text', 'content' => $text],
    'toRecipients' => array_map(fn($a) => ['emailAddress' => ['address' => $a]], $cfg['send_to']),
    'replyTo' => [['emailAddress' => ['address' => $email, 'name' => $name]]]], 'saveToSentItems' => true];
[$code, $body] = post(($cfg['graph_url'] ?? 'https://graph.microsoft.com/v1.0') . '/users/' . rawurlencode($cfg['send_from']) . '/sendMail',
    json_encode($mail), ['Content-Type: application/json', "Authorization: Bearer $token"]);
if ($code !== 202) { error_log("enquiry: sendMail failed, HTTP $code " . (json_decode($body, true)['error']['code'] ?? '')); finish(502, false, SORRY); }
finish(200, true, 'Thank you. We have your enquiry and will reply by email or phone.');
