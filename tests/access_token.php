<?php

// Run with php tests/access_token.php. The namespaced cURL stub never sends a request.
namespace SantiGraviano\LaravelMercadoPago;

require __DIR__ . '/../src/MP.php';

$now = 1000;
$requests = array();
$replies = array();

function time()
{
    global $now;
    return $now;
}

function curl_exec($handle)
{
    global $requests, $replies, $status, $now;
    $requests[] = \curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
    if (!$replies) {
        throw new \Exception('Unexpected request');
    }
    list($status, $body, $elapsed) = array_shift($replies);
    $now += $elapsed;
    return json_encode($body);
}

function curl_getinfo($handle, $option)
{
    global $status;
    return $status;
}

function reply($body, $code = 200, $elapsed = 0)
{
    global $replies;
    $replies[] = array($code, $body, $elapsed);
}

function check($condition, $message)
{
    if (!$condition) {
        throw new \Exception($message);
    }
}

function token($value, $ttl = 3600)
{
    return array('access_token' => $value, 'expires_in' => $ttl);
}

$direct = new MP('direct');
check($direct->get_access_token() === 'direct' && !$requests, 'Direct tokens bypass OAuth');

reply(array('message' => 'rejected'), 401);
try {
    $direct->get_payment(1);
    throw new \Exception('Expected a direct token error');
} catch (MercadoPagoException $e) {
    check($e->getCode() === 401 && $direct->get_access_token() === 'direct', 'Keep caller-supplied tokens');
}
check(array_pop($requests) === MPRestClient::API_BASE_URL . '/v1/payments/1?access_token=direct',
    'Use the direct token unchanged');

$client = new MP('id', 'secret');
reply(token('first'));
check($client->get_access_token() === 'first', 'Initial token');
$now += 59;
check($client->get_access_token() === 'first', 'Reuse a valid token');
check(count($requests) === 1, 'Only one OAuth POST');
$now++;
reply(token('second', 40), 200, 5);
check($client->get_access_token() === 'second', 'Bound reuse even for long lifetimes');
$now += 4;
check($client->get_access_token() === 'second', 'Token still outside expiry margin');
$now++;
reply(token('third'));
check($client->get_access_token() === 'third', 'Count OAuth latency and refresh at expiry margin');

foreach (array(new MP('id', 'secret'), clone $client, unserialize(serialize($client))) as $other) {
    reply(token('other'));
    check($other->get_access_token() === 'other', 'New instances must fetch their own tokens');
}
check($client->get_access_token() === 'third', 'Other instances leave the original token alone');

foreach (array(null, 0, -1, 30, true, '3600', 60.5, array()) as $ttl) {
    $other = new MP('id', 'secret');
    reply($ttl === null ? array('access_token' => 'short') : token('short', $ttl));
    check($other->get_access_token() === 'short', 'Preserve the first response');
    reply(token('fresh'));
    check($other->get_access_token() === 'fresh', 'Skip reuse with missing, unsafe or short lifetime');
}

foreach (array('', ' ', 'invalid token', 123) as $value) {
    $other = new MP('id', 'secret');
    reply(token($value));
    $other->get_access_token();
    reply(token('fresh'));
    check($other->get_access_token() === 'fresh', 'Skip reuse of malformed tokens');
}

reply(array('message' => 'anonymous'), 401);
try {
    $client->get('/public', array('q' => 'test'), false);
    throw new \Exception('Expected an anonymous request error');
} catch (MercadoPagoException $e) {
    check($e->getCode() === 401, 'Preserve anonymous errors');
}
check(end($requests) === MPRestClient::API_BASE_URL . '/public?q=test', 'Respect authenticate=false');
check($client->get_access_token() === 'third', 'Anonymous errors leave cached credentials alone');

foreach (array('get', 'post', 'put', 'delete') as $method) {
    reply(array('id' => 1));
    $client->$method(array('uri' => '/resource', 'params' => array('q' => 'test')));
    check(end($requests) === MPRestClient::API_BASE_URL . '/resource?q=test&access_token=third',
        'Preserve generic request parameters and add the token');
}

foreach (array('get', 'post', 'put', 'delete') as $method) {
    $callerToken = 'caller-supplied';
    $callerParams = array(7 => 'item', 'access_token' => &$callerToken);
    $callerUri = '/resource';
    reply(array('id' => 1));
    $client->$method(array('uri' => &$callerUri, 'params' => &$callerParams));
    check($callerToken === 'caller-supplied', 'Keep the referenced token private on ' . $method);
    check($callerUri === '/resource', 'Keep the signed URL out of the caller URI on ' . $method);
    check(end($requests) === MPRestClient::API_BASE_URL . '/resource?7=item&access_token=third',
        'Preserve numeric keys and send the SDK token on ' . $method);
    $callerParams = array('q' => 'test');
    reply(array('id' => 1));
    $client->$method(array('uri' => '/resource', 'params' => &$callerParams));
    check($callerParams === array('q' => 'test'), 'Do not add credentials to referenced params on ' . $method);
}

$client->sandbox_mode(true);
reply(array());
$client->search_payment(array('status' => 'pending'), 2, 3);
check(end($requests) === MPRestClient::API_BASE_URL . '/sandbox/collections/search?status=pending&offset=2&limit=3&access_token=third',
    'Preserve sandbox mode and filters when authenticating searches');
$callerToken = 'caller-supplied';
reply(array());
$client->search_payment(array('access_token' => &$callerToken));
check($callerToken === 'caller-supplied', 'Keep referenced search filters separate from SDK credentials');
check(strpos(end($requests), 'access_token=third') !== false, 'Use the SDK token for the search');
$client->sandbox_mode(false);

foreach (array(401, 403, 500) as $code) {
    $before = count($requests);
    reply(array('message' => 'rejected'), $code);
    try {
        $client->create_preference(array());
        throw new \Exception('Expected an API error');
    } catch (MercadoPagoException $e) {
        check($e->getCode() === $code && $e->getMessage() === 'rejected', 'Preserve API errors');
    }
    check(count($requests) === $before + 1, 'Never replay a failed write');
    if ($code !== 500) {
        $expected = 'replacement-' . $code;
        reply(token($expected));
    }
    reply(array('id' => 1));
    $client->get_payment(1);
    check(end($requests) === MPRestClient::API_BASE_URL . '/v1/payments/1?access_token=' . $expected,
        'Refresh on the next call only after an auth rejection');
}

$now += 60;
reply(array('message' => 'invalid credentials'), 401);
try {
    $client->get_access_token();
    throw new \Exception('Expected an OAuth error');
} catch (MercadoPagoException $e) {
    check($e->getCode() === 401 && $e->getMessage() === 'invalid credentials', 'Preserve OAuth errors');
}
reply(token('recovered'));
check($client->get_access_token() === 'recovered' && !$replies, 'Recover after a failed refresh');
echo "Access token tests passed\n";
