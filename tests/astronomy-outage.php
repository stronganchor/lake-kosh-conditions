<?php
// Offline regression tests: no WordPress database, credentials or live HTTP.
define('ABSPATH', __DIR__);
define('LKC_VERSION', 'test');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
class WP_Error {
    public function __construct(public $code, public $message, public $data = null) {}
    public function get_error_message() { return $this->message; }
}
class LKC_Settings {
    public static function get() { return ['timezone'=>'America/Chicago', 'forecast_days'=>5, 'refresh_hours'=>3, 'latitude'=>42.9289, 'longitude'=>-89.0332]; }
}
function is_wp_error($v) { return $v instanceof WP_Error; }
function get_transient($k) { return $GLOBALS['cache'][$k] ?? false; }
function set_transient($k, $v, $ttl) { $GLOBALS['cache'][$k]=$v; $GLOBALS['ttl'][$k]=$ttl; }
function delete_transient($k) { unset($GLOBALS['cache'][$k]); }
function wp_generate_uuid4() { return uniqid('test-', true); }
class TestOptions {
    public $options = 'wp_options';
    public $values = [];
    public function prepare($sql, ...$args) { return [$sql, $args]; }
    public function query($statement) {
        list($sql, $args) = $statement;
        list($key, $value) = $args;
        if (strpos($sql, 'INSERT IGNORE') === 0) {
            if (isset($this->values[$key])) return 0;
            $this->values[$key] = $value;
            return 1;
        }
        if (isset($this->values[$key]) && (int)$this->values[$key] <= $value) {
            unset($this->values[$key]);
            return 1;
        }
        return 0;
    }
    public function delete($table, $conditions) {
        $key = $conditions['option_name'];
        if (($this->values[$key] ?? null) === $conditions['option_value']) {
            unset($this->values[$key]);
        }
    }
}
$wpdb = new TestOptions();
function current_time($type) { return '2026-11-25 05:00:00'; }
function home_url($path) { return 'https://example.test/'; }
function add_query_arg($args, $url) { return $url.'?'.http_build_query($args); }
function wp_remote_retrieve_response_code($r) { return $r['response']['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_remote_get($url, $args) {
    $GLOBALS['calls'][]=$args;
    return ($GLOBALS['http'])($url, $args);
}
require __DIR__.'/../includes/class-lkc-astronomy-client.php';
function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
function reset_case($http) { $GLOBALS['cache']=[]; $GLOBALS['ttl']=[]; $GLOBALS['calls']=[]; $GLOBALS['http']=$http; }
function good_response() { return ['response'=>['code'=>200], 'body'=>json_encode(['properties'=>['data'=>['curphase'=>'Full Moon','moondata'=>[], 'sundata'=>[]]]])]; }
$client=new LKC_Astronomy_Client();
reset_case(fn()=>new WP_Error('timeout', 'Provider timed out'));
check(is_wp_error($client->get_astronomy()), 'Cold outage must return fallback error');
check(count($GLOBALS['calls'])===1, 'An outage must stop after the first request');
check($GLOBALS['calls'][0]['timeout']<=2, 'Each request must be bounded');
check($GLOBALS['ttl'][LKC_Astronomy_Client::FAILURE_KEY]===300, 'Retry delay must be five minutes');
check(is_wp_error($client->get_astronomy()), 'Retry delay must preserve fallback');
check(count($GLOBALS['calls'])===1, 'Repeated visitors must not retry the failed provider');
$GLOBALS['http']=fn()=>good_response();
check(count($client->get_astronomy(true)['days'])===5, 'Forced refresh must recover during backoff');
check(!get_transient(LKC_Astronomy_Client::FAILURE_KEY), 'Recovery must clear failure marker');
$before=count($GLOBALS['calls']);
check(count($client->get_astronomy()['days'])===5 && count($GLOBALS['calls'])===$before, 'Warm reads must not make HTTP requests');
LKC_Astronomy_Client::clear_cache();
check(!get_transient(LKC_Astronomy_Client::TRANSIENT_KEY), 'Cache clear must remove data');
reset_case(fn()=>count($GLOBALS['calls'])===1 ? good_response() : new WP_Error('timeout','Failure'));
check(count($client->get_astronomy()['days'])===1, 'Partial good data must survive a later failure');
check(count($GLOBALS['calls'])===2 && $GLOBALS['ttl'][LKC_Astronomy_Client::TRANSIENT_KEY]===300, 'Partial data must retry soon without more failed calls');
LKC_Astronomy_Client::clear_cache();
check(!get_transient(LKC_Astronomy_Client::FAILURE_KEY), 'Explicit clear must also clear backoff');
reset_case(function() { usleep(4100000); return good_response(); });
check(count($client->get_astronomy()['days'])===1 && count($GLOBALS['calls'])===1, 'Exhausted total budget must prevent another daily request');
reset_case(fn()=>['response'=>['code'=>503], 'body'=>'unavailable']);
check(is_wp_error($client->get_astronomy()) && count($GLOBALS['calls'])===1, 'HTTP failures must also back off');
reset_case(function() use ($client) {
    if (count($GLOBALS['calls']) === 1) {
        $concurrent = $client->get_astronomy();
        check(is_wp_error($concurrent) && $concurrent->code === 'lkc_astronomy_refreshing', 'Only the lock owner may refresh');
        check(count($GLOBALS['calls']) === 1, 'The concurrent reader must skip provider work');
    }
    return good_response();
});
$wpdb->values[LKC_Astronomy_Client::LOCK_KEY] = (time() - 1) . ':expired';
check(count($client->get_astronomy()['days']) === 5, 'An expired lease must allow a new refresh');
check(!isset($wpdb->values[LKC_Astronomy_Client::LOCK_KEY]), 'Successful refresh must release the lease');
echo "PASS: cold/warm cache, outage backoff, forced recovery, partial data, clear, total budget, HTTP failure and refresh locking\n";
