<?php
// Database connections
require_once('rates.php');
try {
    $pdo_webcdr = new PDO("mysql:host=localhost;dbname=webcdr;charset=utf8", "webcdr", "@lpha7\$Igm@1");
    $pdo_webcdr->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $pdo_ioscdr = new PDO("mysql:host=localhost;dbname=ios_cdr;charset=utf8", "ios_cdr", "sigma2418");
    $pdo_ioscdr->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("DB Connection failed: " . $e->getMessage());
}

// Fetch processed records from webcdr
$sql = "SELECT * FROM webcdr WHERE processed = 1";
$stmt = $pdo_webcdr->query($sql);
$wtlcdr = $stmt->fetchAll(PDO::FETCH_ASSOC);
$iog_rates = buildRatesTree($pdo_webcdr, 'iog');
$iic_rates = buildRatesTree($pdo_webcdr, 'iic');

foreach ($wtlcdr as $row) {
    // Convert ans_time to YYYY_MM_DD in GMT+6
    $date = new DateTime("@{$row['ans_time']}");
    $date->setTimezone(new DateTimeZone("Asia/Dhaka")); // GMT+6
    $date_str = $date->format("Y_m_d");
    // Determine table name
    if ($row['Outgoing Route ID'] === "IOS") {
        $table = "cdr_iic_" . $date_str;
	$wtlCallID= $row['Called_call_id'];
	$viosFieled = 'ingress_call_info_sip_call_id';
    } elseif ($row['Outgoing Route ID'] === "LCR") {
        $table = "cdr_iog_" . $date_str;
	$wtlCallID= $row['Caller_call_id'];
	$viosFieled = 'egress_call_info_sip_call_id';
    } else {
        continue; // Skip if no match
    }

    // Check if table exists
    $check = $pdo_ioscdr->prepare("SHOW TABLES LIKE :table");
    $check->execute([':table' => $table]);
    if ($check->rowCount() > 0) {
        // Look for matching row
        // Step:1 Check using calling date cdr with same day vios cdr
	$result = searchCdr($pdo_ioscdr, $table, $wtlCallID, $viosFieled);
	// Step:2 If culling date fails to match, check using next day vios cdr
	if (!$result['flag']){ 
		$table = shiftDateInString($table, 1);
		$result = searchCdr($pdo_ioscdr, $table, $wtlCallID, $viosFieled);
	}
	// Step:3 If current and next day fails, check with previous day vios cdr
        if (!$result['flag']){
		$table = shiftDateInString($table, -2);
		$result = searchCdr($pdo_ioscdr, $table, $wtlCallID, $viosFieled);
        }
	// Should match unless vios cdr missing
        if ($result['flag']) {
		handleFlaggedRow($pdo_webcdr, $row, $date, $result['data'], $iic_rates, $iog_rates);
        }
	// If no match, vios cdr is missing, alert in CLI
	else {
		echo "Call ID: ". $row['Called_call_id']."|";
		echo "Ans Time: " . $date->format("Y-m-d H:i:s") . " | ";
		echo "Conversation Time: " . $row['conversation_time'] . " | ";
		echo "Caller Number :" . $row['caller_number'] . " | ";
		echo "Called Number :" . $row['called_number'] . " | \n";
		
	}
    }
}

function searchCdr($pdo, $table, $callId, $viosFieldName) {
    $result['data'] = array();
    $result['flag'] = false;
    try {
        $stmt = $pdo->prepare("SELECT egress_call_info_zone_tgid, ingress_call_info_zone_tgid, duration, ans_name, billable_duration
                                       FROM `$table`
                                       WHERE `$viosFieldName` = :callid LIMIT 1");

        $stmt->execute([":callid" => $callId]);
	$data = $stmt->fetch();
	if($data !== false){
		$result['data'] = $data;
		$result['flag'] = true;
	}
    } catch (Exception $e) {
        // Table might not exist or query error
        //return false;
    }
	return $result;
}

function shiftDateInString(string $str, int $days): string {
    // Match the pattern: prefix + _YYYY_MM_DD
    if (preg_match('/^(.*)_(\d{4})_(\d{2})_(\d{2})$/', $str, $matches)) {
        $prefix = $matches[1];
        $year   = (int)$matches[2];
        $month  = (int)$matches[3];
        $day    = (int)$matches[4];

        // Create a DateTime object
        $date = DateTime::createFromFormat('Y-m-d', "$year-$month-$day");
        if (!$date) {
            return $str; // return original if invalid date
        }

        // Shift the date
        $date->modify(($days >= 0 ? '+' : '') . $days . ' days');

        // Return with new date in the same format
        return sprintf('%s_%04d_%02d_%02d', $prefix, 
            (int)$date->format('Y'),
            (int)$date->format('m'),
            (int)$date->format('d')
        );
    }

    // If format doesn't match, return as is
    return $str;
}

function handleFlaggedRow(PDO $pdo, array $data, DateTime $date, array $vios_data, array $iic_rates, array $iog_rates) {
    // Determine base table name from Outgoing Route ID
    $routeId = $data['Outgoing Route ID'] ?? null;
    $rates = [];
    $icx_tgid = null;
    if ($routeId === 'IOS') {
        $tableName = "wtl_cdr_iic_" . $date->format("Y_m");
	$rates = $iic_rates;
	$icx_tgid = 'egress_call_info_zone_tgid';
    } elseif ($routeId === 'LCR') {
        $tableName = "wtl_cdr_iog_" . $date->format("Y_m");
	$rates = $iog_rates;
	$icx_tgid = 'ingress_call_info_zone_tgid';
    } else {
	echo "Critical error: Problem finding route. Writing to Log file";
	exit();
    }

    // Check if table exists
    $stmt = $pdo->prepare("
        SELECT 1
        FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = :t
        LIMIT 1
    ");
    $stmt->execute([':t' => $tableName]);
    $exists = (bool)$stmt->fetchColumn();

    if (!$exists) {
        // Copy structure
        $pdo->exec("CREATE TABLE `$tableName` LIKE `webcdr_structure`");

        // Find any AUTO_INCREMENT column in source and drop it
        $stmtCols = $pdo->query("SHOW COLUMNS FROM `webcdr_structure`");
        $srcCols = $stmtCols->fetchAll(PDO::FETCH_ASSOC);
        foreach ($srcCols as $col) {
            if (stripos($col['Extra'], 'auto_increment') !== false) {
                $pdo->exec("ALTER TABLE `$tableName` DROP COLUMN `{$col['Field']}`");
                break;
            }
        }

        // Rename copied columns to lowercase + underscore
        $stmtCols = $pdo->query("SHOW COLUMNS FROM `$tableName`");
        $copiedCols = $stmtCols->fetchAll(PDO::FETCH_COLUMN, 0);
        foreach ($copiedCols as $col) {
            $newCol = strtolower(str_replace(' ', '_', $col));
            if ($newCol !== $col) {
                // Keep type definition
                $colInfo = $pdo->query("SHOW COLUMNS FROM `$tableName` LIKE '$col'")->fetch(PDO::FETCH_ASSOC);
                $pdo->exec("ALTER TABLE `$tableName` CHANGE `$col` `$newCol` {$colInfo['Type']}");
            }
        }

        // Add required fields
        $pdo->exec("
            ALTER TABLE `$tableName`
            ADD COLUMN `id` INT AUTO_INCREMENT PRIMARY KEY FIRST,
            ADD COLUMN `rate_id` INT AFTER `id`,
            ADD COLUMN `charge_amount` FLOAT AFTER `rate_id`,
            ADD COLUMN `icx_tgid` VARCHAR(30) AFTER `charge_amount`,
            ADD COLUMN `ans_name` VARCHAR(30) AFTER `icx_tgid`,
            ADD COLUMN `vios_duration` FLOAT AFTER `ans_name`,
            ADD COLUMN `vios_billable_duration` FLOAT AFTER `vios_duration`
        ");
    }

    // Normalize $data keys
    $normalizedData = [];
    foreach ($data as $k => $v) {
        $newKey = strtolower(str_replace(' ', '_', $k));
        if ($newKey !== 'csn') { // exclude csn
            $normalizedData[$newKey] = $v;
        }
    }

    // Target table columns
    $stmtColsTarget = $pdo->query("SHOW COLUMNS FROM `$tableName`");
    $targetCols = $stmtColsTarget->fetchAll(PDO::FETCH_COLUMN, 0);

    // Intersect keys with valid table columns
    $columns = array_values(array_intersect(array_keys($normalizedData), $targetCols));

    // Build quoted column list and placeholders
    $quotedCols = array_map(function ($c) {
        return '`' . str_replace('`', '``', $c) . '`';
    }, $columns);

    $placeholders = [];
    foreach ($columns as $c) {
        $placeholders[] = ':' . $c;
    }

    // Append custom fields
    $quotedCols = array_merge(
        $quotedCols,
        ['`rate_id`', '`charge_amount`', '`icx_tgid`', '`ans_name`', '`vios_duration`', '`vios_billable_duration`']
    );
    $placeholders = array_merge(
        $placeholders,
        [':rate_id', ':charge_amount', ':icx_tgid', ':ans_name', ':vios_duration', ':vios_billable_duration']
    );

    // Prepare SQL
    $sql = "INSERT INTO `$tableName` (" . implode(", ", $quotedCols) . ")
            VALUES (" . implode(", ", $placeholders) . ")";
    $stmtIns = $pdo->prepare($sql);

    // Bind $data values
    foreach ($columns as $col) {
        $stmtIns->bindValue(':' . $col, $normalizedData[$col]);
    }

    //Determining rate related details
    $rateDetails = rateBuilder($data['called_number'], $rates);
    $rate = ['id'=>null, 'charge_amount'=>null];
    if($rateDetails['match']=='true'){
        $billed_duration = calculateSeconds($data['conversation_time'], $rateDetails['result']['pulse']);
	$rate['id'] = $rateDetails['result']['rate_id'];
	$rate['charge_amount'] = round($rateDetails['result']['y_rate'] * $billed_duration / 60, 4);

//        echo "
//              Dialed Number: {$data['called_number']},
//              Destination: {$rateDetails['result']['name']},
//              Destination Code: {$rateDetails['result']['destination_code']},
//              Actual Duration: {$data['conversation_time']},
//              Billable duration: $billed_duration,
//              Pulse: {$rateDetails['result']['pulse']},
//              Rate ID: {$rateDetails['result']['rate_id']}
//              \n";
      }
      else
        echo "Write log file if rate missing \n";

    // Bind custom values from $vios_data
    $stmtIns->bindValue(':rate_id', $rate['id'] ?? null);
    $stmtIns->bindValue(':charge_amount', $rate['charge_amount'] ?? null);
    $stmtIns->bindValue(':icx_tgid', $vios_data[$icx_tgid] ?? null);
    $stmtIns->bindValue(':ans_name', $vios_data['ans_name'] ?? null);
    $stmtIns->bindValue(':vios_duration', $vios_data['duration'] ?? null);
    $stmtIns->bindValue(':vios_billable_duration', $billed_duration ?? null);
        
    // Delete from webcdr if insert succeeded
    try {
    	if($stmtIns->execute()){
        	if (isset($data['csn'])) {
            		$del = $pdo->prepare("DELETE FROM `webcdr` WHERE `csn` = :csn");
            		$del->execute([':csn' => $data['csn']]);
        	}
    	}
    } catch (PDOException $e) {
            if ($e->getCode() == 23000) {
                echo "Duplicate row skipped.\n";
		if (isset($data['csn'])) {
                      $del = $pdo->prepare("DELETE FROM `webcdr` WHERE `csn` = :csn");
                      $del->execute([':csn' => $data['csn']]);
                }

            } else {
                throw $e;
            }
    }
}

?>

