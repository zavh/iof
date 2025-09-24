<?php
// usage: php script.php 2025_09

if ($argc < 2) {
    die("Usage: php {$argv[0]} YYYY_MM\n");
}

$input = $argv[1];
if (!preg_match('/^\d{4}_\d{2}$/', $input)) {
    die("Invalid format. Expected YYYY_MM\n");
}

list($year, $month) = explode("_", $input);

// PDO connection (edit with your DB credentials)
$dsn = "mysql:host=localhost;dbname=ios_cdr;charset=utf8mb4";
$user = "ios_cdr";
$pass = "sigma2418";

try {
    $pdo = new PDO($dsn, $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("DB Connection failed: " . $e->getMessage() . "\n");
}

// Determine last day to check
$currentYear  = date("Y");
$currentMonth = date("m");
if ($year == $currentYear && $month == $currentMonth) {
    $lastDay = date("j"); // today
} else {
    $lastDay = cal_days_in_month(CAL_GREGORIAN, (int)$month, (int)$year);
}

// Collect unique customers and ans_names across all days
$allCustomers = [];
$allAns = [];

// Store daily results
$dailyAnsToCustomer = [];   // [day][ans][customer] = [dur, bill]
$dailyCustomerToAns = [];   // [day][customer][ans] = [dur, bill]

for ($day = 1; $day <= $lastDay; $day++) {
    $table = sprintf("cdr_iic_%04d_%02d_%02d", $year, $month, $day);

    // Check if table exists
    $stmt = $pdo->prepare("SHOW TABLES LIKE :t");
    $stmt->execute([":t" => $table]);
    if ($stmt->rowCount() == 0) {
        echo "Table $table does not exist, skipping.\n";
        continue;
    }

    echo "Processing $table...\n";

    // ans -> customer
    $sql = "SELECT ans_name AS ans,
                   egress_call_info_zone_customer AS customer,
                   SUM(duration) AS dur,
                   SUM(billable_duration) AS bill
            FROM $table
            GROUP BY ans_name, egress_call_info_zone_customer";
    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $ans = $r['ans'] ?? 'UNKNOWN';
        $cust = $r['customer'] ?? 'UNKNOWN';
        $dailyAnsToCustomer[$day][$ans][$cust] = [
            'dur'  => (int)$r['dur'],
            'bill' => (int)$r['bill']
        ];
        $allCustomers[$cust] = true;
        $allAns[$ans] = true;
    }

    // customer -> ans
    $sql = "SELECT egress_call_info_zone_customer AS customer,
                   ans_name AS ans,
                   SUM(duration) AS dur,
                   SUM(billable_duration) AS bill
            FROM $table
            GROUP BY egress_call_info_zone_customer, ans_name";
    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $ans = $r['ans'] ?? 'UNKNOWN';
        $cust = $r['customer'] ?? 'UNKNOWN';
        $dailyCustomerToAns[$day][$cust][$ans] = [
            'dur'  => (int)$r['dur'],
            'bill' => (int)$r['bill']
        ];
        $allCustomers[$cust] = true;
        $allAns[$ans] = true;
    }
}

// Sort keys
$allCustomers = array_keys($allCustomers);
sort($allCustomers);
$allAns = array_keys($allAns);
sort($allAns);

// === Write ans_to_customer CSV ===
$file1 = "cdr_summary_{$input}_ans_to_customer.csv";
$fp1 = fopen($file1, "w");

// Header
$header = ["Day","Type","ANS"];
foreach ($allCustomers as $c) {
    $header[] = $c . " Duration";
    $header[] = $c . " Billable";
}
fputcsv($fp1, $header);

// Rows
for ($day = 1; $day <= $lastDay; $day++) {
    if (!isset($dailyAnsToCustomer[$day])) continue;
    foreach ($dailyAnsToCustomer[$day] as $ans => $custData) {
        $row = [sprintf("%04d-%02d-%02d",$year,$month,$day),"ans_to_customer",$ans];
        foreach ($allCustomers as $c) {
            $row[] = $custData[$c]['dur']  ?? 0;
            $row[] = $custData[$c]['bill'] ?? 0;
        }
        fputcsv($fp1,$row);
    }
}
fclose($fp1);

// === Write customer_to_ans CSV ===
$file2 = "cdr_summary_{$input}_customer_to_ans.csv";
$fp2 = fopen($file2, "w");

// Header
$header = ["Day","Type","Customer"];
foreach ($allAns as $a) {
    $header[] = $a . " Duration";
    $header[] = $a . " Billable";
}
fputcsv($fp2, $header);

// Rows
for ($day = 1; $day <= $lastDay; $day++) {
    if (!isset($dailyCustomerToAns[$day])) continue;
    foreach ($dailyCustomerToAns[$day] as $cust => $ansData) {
        $row = [sprintf("%04d-%02d-%02d",$year,$month,$day),"customer_to_ans",$cust];
        foreach ($allAns as $a) {
            $row[] = $ansData[$a]['dur']  ?? 0;
            $row[] = $ansData[$a]['bill'] ?? 0;
        }
        fputcsv($fp2,$row);
    }
}
fclose($fp2);

echo "\nCSV files generated:\n - $file1\n - $file2\n";

