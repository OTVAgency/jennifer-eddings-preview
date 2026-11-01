<?php
/**
 * Jennifer Eddings — contact form handler (static site + PHP on SiteGround).
 *
 * Receives POST from the inquiry form on /index.html, validates, and emails
 * with PHP mail(). Stores NO submissions. Writes only rate-limit / nonce files
 * (hashed IP + timestamps) under the system temp dir.
 */

// ---------------------------------------------------------------- CONFIG ----
$TO            = 'jennifer.eddingsrn@gmail.com';
$CC            = '';
$BCC           = '';
$FROM          = 'no-reply@jennifereddings.com';
$SITE_NAME     = 'Jennifer Eddings';
$ALLOWED_HOSTS = ['jennifereddings.com', 'www.jennifereddings.com'];
$RATE_MAX      = 5;      // max submissions per IP ...
$RATE_WINDOW   = 3600;   // ... per this many seconds
$MIN_FILL_MS   = 4000;   // min ms between token issue and submit
$TOKEN_MAX_AGE = 7200;   // token valid for 2 hours
const JE_FORM_SECRET = 'ecfe6730b4e29c1e4ade125bb732a232e3bc481b290f4931b41072934c7f89af';
$SPAM_LOG = true;
// ----------------------------------------------------------------------------

mb_internal_encoding('UTF-8');

function wants_json(): bool {
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    return stripos($accept, 'application/json') !== false
        || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');
}

function respond(int $status, bool $ok, string $message, array $extra = []): void {
    http_response_code($status);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if (wants_json()) {
        header('Content-Type: application/json; charset=UTF-8');
        // success key matches existing main.js JSON success-key check (data.success)
        echo json_encode(
            ['success' => $ok, 'message' => $message] + $extra,
            JSON_UNESCAPED_UNICODE
        );
        exit;
    }
    header('Content-Type: text/html; charset=UTF-8');
    $title = $ok ? 'Thank you' : 'We could not send your message';
    $m = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow"><title>' . $title . ' | Jennifer Eddings</title>'
       . '<style>body{margin:0;background:#1a0f24;color:#f6f0e6;font-family:Georgia,serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:1.5rem}'
       . 'main{max-width:34rem;background:#2a1733;border-radius:1.5rem;padding:2rem 2.25rem;border:1px solid rgba(246,240,230,.12)}h1{font-weight:500;margin-top:0}'
       . 'a{color:#e8c9a0}</style></head><body><main>'
       . '<h1>' . $title . '</h1><p>' . $m . '</p><p><a href="/">&larr; Back to Jennifer Eddings</a></p>'
       . '</main></body></html>';
    exit;
}

function clean_line(string $s, int $max): string {
    $s = str_replace(["\r", "\n", "\t", "\0"], ' ', $s);
    $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? '';
    $s = trim(preg_replace('/\s{2,}/u', ' ', $s) ?? '');
    return mb_substr($s, 0, $max);
}

function clean_text(string $s, int $max): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = str_replace("\0", '', $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    $s = preg_replace("/\n{3,}/", "\n\n", trim($s)) ?? '';
    return mb_substr($s, 0, $max);
}

function je_state_dir(string $sub): ?string {
    $d = rtrim(sys_get_temp_dir(), '/') . '/' . $sub;
    return (is_dir($d) || @mkdir($d, 0700, true)) ? $d : null;
}

function je_ip_hash(): string {
    return substr(hash('sha256', 'je-ip|' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . JE_FORM_SECRET), 0, 16);
}

function spam_log(string $reason, string $email = ''): void {
    global $SPAM_LOG;
    if (!$SPAM_LOG || !($d = je_state_dir('je-spamlog'))) { return; }
    $dom = ($p = strrpos($email, '@')) !== false ? substr($email, $p + 1) : '';
    @file_put_contents(
        $d . '/rejected.log',
        date('c') . "\t" . $reason . "\tip:" . je_ip_hash() . "\tdomain:" . preg_replace('/[^a-z0-9.\-]/i', '', $dom) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

function silent_reject(string $reason, string $email = ''): void {
    spam_log($reason, $email);
    respond(200, true, 'Thank you — your inquiry was sent. We will be in touch soon.');
}

function make_token(): string {
    $ts = (string) time();
    $nonce = bin2hex(random_bytes(12));
    return $ts . '.' . $nonce . '.' . hash_hmac('sha256', $ts . '.' . $nonce, JE_FORM_SECRET);
}

/** Returns '' if valid, else a reason. Marks nonce used (one-time). */
function check_token(string $tok, int $minMs, int $maxAge): string {
    if (!preg_match('/^(\d{10})\.([a-f0-9]{24})\.([a-f0-9]{64})$/', $tok, $m)) { return 'token-missing'; }
    if (!hash_equals(hash_hmac('sha256', $m[1] . '.' . $m[2], JE_FORM_SECRET), $m[3])) { return 'token-bad-sig'; }
    $age = time() - (int) $m[1];
    if ($age * 1000 < $minMs) { return 'too-fast'; }
    if ($age > $maxAge) { return 'token-expired'; }
    if ($d = je_state_dir('je-nonces')) {
        $f = $d . '/' . $m[2];
        if (file_exists($f)) { return 'token-replay'; }
        @touch($f);
        if (mt_rand(1, 20) === 1) {
            foreach (glob($d . '/*') ?: [] as $g) {
                if (@filemtime($g) < time() - $maxAge - 60) { @unlink($g); }
            }
        }
    }
    return '';
}

function spam_reason(string $name, string $email, string $message, string $org = ''): string {
    $url = '~(https?://|www\.|<a\s|</a>|\[url|\[link|href\s*=|\b[a-z0-9-]+\.(com|net|org|io|co|biz|info|xyz|ru|top|site|online|shop|store|app|ai)\b)~i';
    if (preg_match($url, $message)) { return 'url-in-message'; }
    if (preg_match($url, $name) || preg_match('~[@/\\\\<>]~', $name)) { return 'url-in-name'; }
    if ($org !== '' && preg_match($url, $org)) { return 'url-in-org'; }
    $kw = [
        'seo', 'search engine', 'backlink', 'web traffic', 'website traffic', 'google ranking',
        'crypto', 'bitcoin', 'btc', 'ethereum', 'forex', 'casino', 'viagra', 'cialis',
        'marketing services', 'digital marketing', 'lead generation', 'guest post',
        'dear sir', 'dear website owner', 'dear business owner', 'whatsapp', 'telegram',
        'ai chatbot', 'outsourc', 'virtual assistant', 'unsubscribe', 'opt-out',
    ];
    $hay = mb_strtolower($name . ' ' . $org . ' ' . $message);
    foreach ($kw as $k) {
        if (preg_match('~\b' . preg_quote($k, '~') . '~u', $hay)) { return 'keyword:' . $k; }
    }
    $letters = preg_match_all('/\p{L}/u', $message);
    $latin   = preg_match_all('/\p{Latin}/u', $message);
    if ($letters >= 10 && $latin / max($letters, 1) < 0.6) { return 'non-latin'; }
    $disposable = [
        'mailinator.com', 'guerrillamail.com', 'guerrillamail.info', 'sharklasers.com',
        '10minutemail.com', 'tempmail.com', 'temp-mail.org', 'yopmail.com', 'trashmail.com',
        'getnada.com', 'dispostable.com', 'maildrop.cc', 'throwawaymail.com', 'fakeinbox.com',
        'mailnesia.com', 'mintemail.com', 'emailondeck.com', 'tempr.email', 'moakt.com',
    ];
    $dom = strtolower(substr(strrchr($email, '@') ?: '', 1));
    foreach ($disposable as $d) {
        if ($dom === $d || str_ends_with($dom, '.' . $d)) { return 'disposable-email'; }
    }
    return '';
}

// ------------------------------------------------- token issue (GET) -------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['token'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode(['token' => make_token()]);
    exit;
}

// ---------------------------------------------------------------- method ----
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, false, 'This page only accepts form submissions. Please use the contact form on the home page.');
}

// ---------------------------------------- same-origin check (CSRF-lite) ------
$src  = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
$host = $src !== '' ? strtolower((string) parse_url($src, PHP_URL_HOST)) : '';
if ($host === '' || !in_array($host, $ALLOWED_HOSTS, true)) {
    respond(403, false, 'Your request could not be verified. Please use the form on jennifereddings.com.');
}

// ------------------------------------------------------------- honeypot -----
if (trim((string) ($_POST['_honey'] ?? '')) !== '') {
    silent_reject('honeypot');
}

// ------------------------------------------- signed token (needs JS) -------
$tokReason = check_token(is_string($_POST['form_token'] ?? null) ? $_POST['form_token'] : '', $MIN_FILL_MS, $TOKEN_MAX_AGE);
if ($tokReason !== '') {
    silent_reject($tokReason, is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
}

// ------------------------------------------------ input (strings only) ------
$in = [];
foreach (['name', 'email', 'organization', 'interest', 'message'] as $k) {
    $v = $_POST[$k] ?? '';
    $in[$k] = is_string($v) ? $v : '';
}
if (preg_match('/[\r\n]/', $in['name'] . $in['email'] . $in['organization'] . $in['interest'])) {
    silent_reject('header-injection', '');
}

$name    = clean_line($in['name'], 100);
$email   = clean_line($in['email'], 254);
$org     = clean_line($in['organization'], 160);
$interest = clean_line($in['interest'], 120);
$message = clean_text($in['message'], 5000);

$ALLOWED_INTERESTS = [
    'Speaking / keynote',
    'Podcast guest or feature',
    'Sponsorship / partnership',
    'Media / interview',
    'Something else',
];
if (!in_array($interest, $ALLOWED_INTERESTS, true)) { $interest = ''; }

$errors = [];
if ($name === '')    { $errors['name'] = 'required'; }
if ($message === '') { $errors['message'] = 'required'; }
if ($interest === '') { $errors['interest'] = 'required'; }
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n,;<>"\s]/', $email)) {
    $errors['email'] = $email === '' ? 'required' : 'invalid';
}
if ($errors) {
    $msg = isset($errors['email']) && $errors['email'] === 'invalid' && count($errors) === 1
        ? 'Please enter a valid email address.'
        : 'Please add your name, a valid email, an interest, and a short message.';
    respond(422, false, $msg, ['fields' => $errors]);
}

if (($why = spam_reason($name, $email, $message, $org)) !== '') {
    silent_reject($why, $email);
}

// ------------------------------------------------------------ rate limit ----
$ip    = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rdir  = rtrim(sys_get_temp_dir(), '/') . '/je-ratelimit';
$rfile = null;
if (is_dir($rdir) || @mkdir($rdir, 0700, true)) {
    $rfile = $rdir . '/' . hash('sha256', 'je-rl|' . $ip . '|' . __DIR__) . '.json';
    if (mt_rand(1, 20) === 1) {
        foreach (glob($rdir . '/*.json') ?: [] as $f) {
            if (@filemtime($f) < time() - 2 * $RATE_WINDOW) { @unlink($f); }
        }
    }
}
$fh = null;
$stamps = [];
if ($rfile !== null && ($fh = @fopen($rfile, 'c+'))) {
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $arr = json_decode($raw ?: '[]', true);
    $stamps = is_array($arr)
        ? array_values(array_filter($arr, fn($t) => is_int($t) && $t > time() - $RATE_WINDOW))
        : [];
    if (count($stamps) >= $RATE_MAX) {
        flock($fh, LOCK_UN);
        fclose($fh);
        $retry = max(1, $RATE_WINDOW - (time() - min($stamps)));
        header('Retry-After: ' . $retry);
        respond(429, false, 'Too many messages from your connection. Please try again later.');
    }
}

// ------------------------------------------------------------------ mail ----
function enc_header(string $s): string {
    return preg_match('/[^\x20-\x7E]/', $s) ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n") : $s;
}

$subject = 'Jennifer Eddings — website inquiry';
$body  = "New website inquiry from {$SITE_NAME}.\n\n";
$body .= "Name:         {$name}\n";
$body .= "Email:        {$email}\n";
$body .= "Organization: " . ($org !== '' ? $org : '(not provided)') . "\n";
$body .= "Interest:     " . ($interest !== '' ? $interest : '(not selected)') . "\n\n";
$body .= "Message:\n{$message}\n\n";
$body .= "--\nSent via the contact form at https://jennifereddings.com/\n"
       . "Reply to this email to respond to the sender. Nothing is stored on the website.\n";
$body = str_replace("\n", "\r\n", $body);

$headers = [
    'From: ' . enc_header($SITE_NAME) . ' <' . $FROM . '>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: jennifereddings.com contact form',
];
if ($CC !== '')  { array_splice($headers, 1, 0, 'Cc: ' . $CC); }
if ($BCC !== '') { array_splice($headers, 1, 0, 'Bcc: ' . $BCC); }

if (preg_match('/[\r\n]/', $email . $name . $subject)) { silent_reject('header-injection', $email); }
$sent = @mail($TO, enc_header($subject), $body, implode("\r\n", $headers), '-f' . $FROM);

if ($sent && $fh) {
    $stamps[] = time();
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($stamps));
    fflush($fh);
}
if ($fh) { flock($fh, LOCK_UN); fclose($fh); }

if (!$sent) {
    error_log('jennifereddings contact.php: mail() failed');
    respond(500, false, 'Sorry, your message could not be sent right now. Please try again in a moment.');
}
respond(200, true, 'Thank you — your inquiry was sent. We will be in touch soon.');
