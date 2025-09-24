<?php
require 'config_loader.php';
$config = load_config(__DIR__ . '/app.conf');
$webcdr_pdo = get_webcdr_db_pdo($config);
$ioscdr_pdo = get_db_pdo($config);

// === INPUTS ===
// Example: php script.php 2025_08_27 iic
if ($argc < 3) {
    echo "Usage: php {$argv[0]} YYYY_MM_DD [iog|iic]\n";
    exit(1);
}
$date_input = $argv[1]; // YYYY_MM_DD
$prefix = strtolower($argv[2]); // iog or iic

// Validate prefix
if (!in_array($prefix, ['iog', 'iic'])) {
    echo "Invalid prefix. Must be 'iog' or 'iic'.\n";
    exit(1);
}

// Parse year, month
[$year, $month, $day] = explode('_', $date_input);

// Build table names
$ioscdr_table = "cdr_{$prefix}_{$date_input}";
$webcdr_table = "wtl_cdr_{$prefix}_{$year}_{$month}";

// === QUERY IOSCDR ===
$sql_ioscdr = "SELECT ingress_call_info_sip_call_id, ingress_call_info_answer_ts
               FROM {$ioscdr_table}
               WHERE status = 'S'";

$stmt_ioscdr = $ioscdr_pdo->query($sql_ioscdr);
$rows = $stmt_ioscdr->fetchAll(PDO::FETCH_ASSOC);

// === LOOP THROUGH RESULTS ===
foreach ($rows as $row) {
    $sip_id = $row['ingress_call_info_sip_call_id'];
    $ios_ans_ts = $row['ingress_call_info_answer_ts'];

    // Convert ingress_call_info_answer_ts (YYYYMMDDHHMMSSmmm → YYYY-MM-DD HH:MM:SS)
    $ios_time = substr($ios_ans_ts, 0, 14); // take first 14 chars YYYYMMDDHHMMSS
    $ios_fmt = DateTime::createFromFormat('YmdHis', $ios_time)->format('Y-m-d H:i:s');

    // === QUERY WEBCDR ===
    $sql_webcdr = "SELECT ans_time FROM {$webcdr_table} WHERE called_call_id = :sip_id LIMIT 1";
    $stmt_webcdr = $webcdr_pdo->prepare($sql_webcdr);
    $stmt_webcdr->execute([':sip_id' => $sip_id]);
    $web_row = $stmt_webcdr->fetch(PDO::FETCH_ASSOC);

    if ($web_row) {
        $ans_time_unix = $web_row['ans_time'];
	$dt = new DateTime("@$ans_time_unix"); // create from unix timestamp
	$dt->setTimezone(new DateTimeZone('Asia/Dhaka')); // GMT+6
	$web_fmt = $dt->format('Y-m-d H:i:s');
    } else {
        $web_fmt = "NOT FOUND";
    }

    // === OUTPUT ===
    echo "SIP Call-ID: {$sip_id}\n";
    echo " ioscdr Answer TS: {$ios_fmt}\n";
    echo " webcdr Ans Time : {$web_fmt}\n";
    echo "----------------------------------------\n";
}

