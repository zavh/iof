<?php
// ans_rates_matcher.php
// Usage: php ans_rates_matcher.php
// Edit DB connection settings below as needed.

$DB_HOST = 'localhost';
$DB_USER = 'webcdr';
$DB_PASS = "@lpha7\$Igm@1";
$DB_NAME = 'webcdr';

// file path
$confPath = __DIR__ . '/../config/iog_ans_prefix.conf';

// --- Helper functions ------------------------------------------------------
function buildTreeFromPrefixMap(array $pairs)
{
    $tree = [];
    foreach ($pairs as $pair) {
        list($prefix, $value) = $pair;
        $node =& $tree;
        // traverse/create node for each character in prefix
        $chars = preg_split('//u', trim($prefix), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars as $c) {
            if (!isset($node[$c])) $node[$c] = [];
            $node =& $node[$c];
        }
        // store the final value at a reserved key
        $node['__value'] = $value;
        unset($node);
    }
    return $tree;
}

// longest-prefix match: take the input string and walk down tree as long as possible
function findBestMatchInTree(array $tree, string $number)
{
    $node = $tree;
    $best = null;
    $chars = preg_split('//u', trim($number), -1, PREG_SPLIT_NO_EMPTY);
    foreach ($chars as $c) {
        if (!isset($node[$c])) break;
        $node = $node[$c];
        if (isset($node['__value'])) $best = $node['__value'];
    }
    return $best;
}

function buildRatesTreeFromRows(array $rows)
{
    // rows are arrays with keys: id, destination, destination_code, x_rate, y_rate, pulse
    $tree = [];
    foreach ($rows as $r) {
        $code = (string)$r['destination_code'];
        $node =& $tree;
        $chars = preg_split('//u', $code, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars as $c) {
            if (!isset($node[$c])) $node[$c] = [];
            $node =& $node[$c];
        }
        // store branch payload
        $node['__rate'] = [
            'id' => $r['id'],
            'destination' => $r['destination'],
            'x_rate' => $r['x_rate'],
            'y_rate' => $r['y_rate'],
            'pulse' => $r['pulse'],
        ];
        unset($node);
    }
    return $tree;
}

// escape for SQL literal
function esc($conn, $s)
{
    return "'" . mysqli_real_escape_string($conn, $s) . "'";
}

// ------------------ Load conf file and build ans_identifier ----------------
if (!file_exists($confPath)) {
    fwrite(STDERR, "Config file not found: $confPath\n");
    exit(1);
}

$lines = file($confPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$pairs = [];
foreach ($lines as $line) {
    // each line separated by comma - assume CSV-like simple two columns
    $parts = array_map('trim', explode(',', $line));
    if (count($parts) < 2) continue;
    $prefix = $parts[0];
    $value = $parts[1];
    $pairs[] = [$prefix, $value];
}

$ans_identifier = buildTreeFromPrefixMap($pairs);

// ------------------ Connect to DB -----------------------------------------
$conn = mysqli_connect($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
if (!$conn) {
    fwrite(STDERR, "DB connect error: " . mysqli_connect_error() . "\n");
    exit(1);
}

// ------------------ Read rates table and build rates tree ------------------
$ratesRows = [];
$res = mysqli_query($conn, "SELECT id, destination, destination_code, x_rate, y_rate, pulse FROM webcdr_iog_rates");
if (!$res) {
    fwrite(STDERR, "Query error: " . mysqli_error($conn) . "\n");
    exit(1);
}
while ($row = mysqli_fetch_assoc($res)) {
    $ratesRows[] = $row;
}
mysqli_free_result($res);

$rates = buildRatesTreeFromRows($ratesRows);

// ------------------ Scan CDR table for problematic rows -------------------
$table = 'wtl_cdr_iog_2025_09';
$sql = "SELECT id, caller_number, called_number, rate_id, ans_name FROM `$table` WHERE rate_id IS NULL OR ans_name = 'Unknown'";
$res = mysqli_query($conn, $sql);
if (!$res) {
    fwrite(STDERR, "Query error: " . mysqli_error($conn) . "\n");
    exit(1);
}

$updates = [];
while ($row = mysqli_fetch_assoc($res)) {
    $id = $row['id'];
    $caller = $row['caller_number'];
    $called = $row['called_number'];
    $rate_id = $row['rate_id'];
    $ans_name = $row['ans_name'];

    // If ans_name is Unknown -> try to match caller_number in ans_identifier
    if ($ans_name === 'Unknown') {
        $match = findBestMatchInTree($ans_identifier, $caller);
        if ($match !== null) {
            // Show SQL update to replace Unknown
            $q = "UPDATE `$table` SET ans_name = " . esc($conn, $match) . " WHERE id = " . intval($id) . ";";
            $updates[] = $q;
            echo $q . PHP_EOL;
        } else {
            // no match
            fwrite(STDOUT, "No ans_identifier match for caller_number={$caller} (id={$id})\n");
        }
    }

    // If rate_id is NULL -> try to match called_number in rates tree
    if ($rate_id === null || $rate_id === '') {
        // find best match in rates tree and get rate id
        $node = $rates;
        $best = null;
        $chars = preg_split('//u', trim($called), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars as $c) {
            if (!isset($node[$c])) break;
            $node = $node[$c];
            if (isset($node['__rate'])) $best = $node['__rate'];
        }
        if ($best !== null) {
            $foundRateId = intval($best['id']);
            $q = "UPDATE `$table` SET rate_id = " . intval($foundRateId) . " WHERE id = " . intval($id) . ";";
            $updates[] = $q;
            echo $q . PHP_EOL;
        } else {
            fwrite(STDOUT, "No rates match for called_number={$called} (id={$id})\n");
        }
    }
}

mysqli_free_result($res);

// Summary
$cnt = count($updates);
fwrite(STDOUT, "\nFound $cnt update(s) (only SQL statements printed above).\n");

// close
mysqli_close($conn);

// If you want to actually execute the generated updates instead of printing them,
// you can add execution logic (with careful backup) here.

?>
