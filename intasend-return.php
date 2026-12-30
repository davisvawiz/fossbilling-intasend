<?php
/**
 * IntaSend browser-return relay for FOSSBilling 0.8.9.
 * Place beside FOSSBilling's ipn.php file.
 *
 * The relay runs FOSSBilling's existing payment callback as a same-origin fetch,
 * then sends the browser through FOSSBilling's native /invoice/payment-return route.
 * It never marks an invoice paid itself; the gateway adapter verifies IntaSend status.
 */
declare(strict_types=1);

function fail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    echo $message;
    exit;
}

$token = $_GET['cb'] ?? '';
if (!is_string($token) || $token === '' || strlen($token) > 12000 || !preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
    fail(400, 'Invalid payment return token. Please contact your billing administrator.');
}
$base64 = strtr($token, '-_', '+/');
$base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
$callback = base64_decode($base64, true);
if (!is_string($callback) || $callback === '') {
    fail(400, 'Invalid payment return token. Please contact your billing administrator.');
}

$parts = parse_url($callback);
if (!is_array($parts)
    || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
    || empty($parts['host'])
    || strtolower((string) basename((string) ($parts['path'] ?? ''))) !== 'ipn.php'
    || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
    fail(400, 'Invalid FOSSBilling callback URL. Please contact your billing administrator.');
}

// Restrict the callback to this exact host to prevent open redirects or SSRF.
$relayHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$callbackHost = strtolower((string) $parts['host']);
$relayHost = preg_replace('/:\\d+$/', '', $relayHost);
if ($relayHost === '' || !hash_equals($relayHost, $callbackHost)) {
    fail(400, 'Payment callback host mismatch. Please contact your billing administrator.');
}

$query = [];
if (!empty($parts['query'])) {
    parse_str((string) $parts['query'], $query);
}
$invoiceHash = $query['invoice_hash'] ?? '';
if (!is_string($invoiceHash) || preg_match('/^[a-z0-9]+$/D', $invoiceHash) !== 1) {
    fail(400, 'Invalid invoice return reference. Please contact your billing administrator.');
}
if (($query['redirect'] ?? null) !== '1' || empty($query['invoice_id']) || empty($query['gateway_id'])) {
    fail(400, 'Incomplete FOSSBilling callback URL. Please contact your billing administrator.');
}

// Forward only IntaSend's expected browser-return identifiers.
foreach (['checkout_id', 'id', 'signature', 'tracking_id', 'api_ref'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key]) && $_GET[$key] !== '') {
        $query[$key] = $_GET[$key];
    }
}
// The browser fetch must receive the JSON result from ipn.php. If redirect=1
// remains set, ipn.php redirects even when transaction processing returns an error.
unset($query['redirect']);

$target = $parts['scheme'] . '://' . $parts['host'];
if (isset($parts['port'])) {
    $target .= ':' . (int) $parts['port'];
}
$target .= (string) $parts['path'] . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

$callbackJson = json_encode($target, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$prefix = rtrim(str_replace('\\\\', '/', dirname((string) $parts['path'])), '/');
$returnPath = ($prefix === '' ? '' : $prefix) . '/invoice/payment-return';
$returnUrl = $parts['scheme'] . '://' . $parts['host'];
if (isset($parts['port'])) {
    $returnUrl .= ':' . (int) $parts['port'];
}
$returnUrl .= $returnPath . '?' . http_build_query(['status' => 'ok', 'hash' => $invoiceHash], '', '&', PHP_QUERY_RFC3986);
$returnJson = json_encode($returnUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$nonce = base64_encode(random_bytes(18));

http_response_code(200);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light">
  <title>Secure payment return</title>
  <style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
    :root { color-scheme: light; font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; background: #f3f6fb; color: #152238; }
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px 16px; background: radial-gradient(ellipse at top, #e4efff 0, #f3f6fb 52%, #f8fafc 100%); }
    .page { width: 100%; max-width: 520px; }
    .brand { display: flex; justify-content: center; align-items: center; gap: 10px; margin: 0 auto 22px; color: #12233e; font-size: 20px; font-weight: 800; letter-spacing: -.6px; }
    .brand-mark { display: grid; place-items: center; width: 38px; height: 38px; border-radius: 12px; background: #1458d4; color: white; box-shadow: 0 7px 16px rgba(20,88,212,.22); font-size: 18px; }
    .card { overflow: hidden; background: #fff; border: 1px solid #e3eaf4; border-radius: 22px; box-shadow: 0 18px 55px rgba(22,42,77,.10); }
    .topline { height: 5px; background: linear-gradient(90deg, #1458d4, #29a3f5); }
    .content { padding: 34px 32px 30px; text-align: center; }
    .status-art { width: 76px; height: 76px; display: grid; place-items: center; margin: 0 auto 22px; border-radius: 50%; background: #edf5ff; color: #1458d4; }
    .spinner { width: 34px; height: 34px; border: 3px solid #c8dcff; border-top-color: #1458d4; border-radius: 50%; animation: spin .85s linear infinite; }
    @keyframes spin { to { transform: rotate(360deg); } }
    h1 { margin: 0 0 12px; font-size: clamp(23px, 5vw, 29px); line-height: 1.2; letter-spacing: -.8px; color: #14243d; }
    .message { margin: 0; color: #5b6b82; font-size: 15px; line-height: 1.75; overflow-wrap: anywhere; }
    .secure-note { display: flex; align-items: center; justify-content: center; gap: 7px; margin-top: 22px; color: #7b899d; font-size: 12px; }
    .secure-note svg { flex: 0 0 auto; }
    .actions { padding: 0 32px 30px; }
    .continue { display: block; width: 100%; padding: 15px 20px; border-radius: 12px; background: #1458d4; color: #fff; text-align: center; text-decoration: none; font-size: 15px; font-weight: 700; box-shadow: 0 7px 16px rgba(20,88,212,.18); transition: background .15s ease, transform .15s ease; }
    .continue:hover { background: #0f48b3; transform: translateY(-1px); }
    .continue:focus-visible { outline: 3px solid #9fc2ff; outline-offset: 3px; }
    .footer { margin: 18px 0 0; color: #8491a4; font-size: 12px; text-align: center; line-height: 1.6; }
    .status-art.error { background: #fff1f0; color: #b42318; }
    .status-art.success { background: #eaf8ef; color: #17803d; }
    .status-art.error .spinner, .status-art.success .spinner { display: none; }
    .symbol { display: none; font-size: 34px; line-height: 1; font-weight: 700; }
    .status-art.error .symbol, .status-art.success .symbol { display: block; }
    @media (max-width: 420px) { body { padding: 18px 12px; } .content { padding: 28px 22px 24px; } .actions { padding: 0 22px 24px; } .brand { margin-bottom: 17px; } }
    @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: .01ms !important; transition-duration: .01ms !important; } }
  </style>
</head>
<body>
  <main class="page">
    <div class="brand" aria-label="IntaSend payment return">
      <span class="brand-mark" aria-hidden="true">D</span>
      <span>Secure Payment</span>
    </div>
    <section class="card" aria-labelledby="heading">
      <div class="topline" aria-hidden="true"></div>
      <div class="content">
        <div class="status-art" id="status-art" aria-hidden="true">
          <span class="spinner"></span>
          <span class="symbol" id="status-symbol">!</span>
        </div>
        <h1 id="heading">Confirming your payment</h1>
        <p class="message" id="message" role="status" aria-live="polite">Please wait while we securely check your payment and return you to your invoice. Keep this page open for a moment.</p>
        <div class="secure-note">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M7 10V7a5 5 0 0 1 10 0v3M6 10h12v10H6z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          Secure payment return
        </div>
      </div>
      <div class="actions">
        <a class="continue" id="continue" href="<?= htmlspecialchars($returnUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">Continue to invoice</a>
      </div>
    </section>
    <p class="footer">If your invoice does not update after a short wait, open it to check the latest status. Contact your billing administrator if it remains unpaid.</p>
  </main>
<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
(async () => {
  const message = document.getElementById('message');
  const link = document.getElementById('continue');
  const art = document.getElementById('status-art');
  const heading = document.getElementById('heading');
  try {
    // Same-origin fetch sends the browser's existing FOSSBilling session cookie.
    // ipn.php performs the real transaction verification and returns its normal redirect.
    const response = await fetch(<?= $callbackJson ?>, {
      method: 'GET', credentials: 'same-origin', cache: 'no-store', redirect: 'follow'
    });
    const contentType = response.headers.get('content-type') || '';
    let result = null;
    if (contentType.includes('application/json')) {
      result = await response.json();
    }
    if (!response.ok) {
      const detail = result && result.error && result.error.message;
      throw new Error(detail || ('The payment callback returned HTTP ' + response.status + '.'));
    }
    if (!result || result.error || result.result === null || typeof result.result === 'undefined') {
      const detail = result && result.error && result.error.message;
      throw new Error(detail || 'FOSSBilling did not confirm the payment callback.');
    }
    heading.textContent = 'Payment check complete';
    message.textContent = 'The payment callback was processed. Opening your invoice…';
    art.classList.add('success');
    document.getElementById('status-symbol').textContent = '✓';
    window.location.replace(<?= $returnJson ?>);
  } catch (error) {
    // Keep the invoice link available, but do not report a successful callback.
    const detail = error && typeof error.message === 'string' ? error.message : '';
    heading.textContent = 'We could not confirm the return';
    message.textContent = 'Your payment may still be processing. ' + (detail ? detail + ' ' : '') + 'Use “Continue to invoice” to check the invoice, or contact your billing administrator if it remains unpaid.';
    art.classList.add('error');
    document.getElementById('status-symbol').textContent = '!';
    link.focus({ preventScroll: true });
  }
})();
</script>
</body>
</html>
