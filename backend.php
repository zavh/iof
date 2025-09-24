<?php
ini_set('memory_limit', '1024M');
set_time_limit(0);
require_once('rates.php');
// ------------------------------
// Load app.conf
// ------------------------------
$appConf = [];
$appConfFile = __DIR__ . "/config/app.conf";
if (!file_exists($appConfFile)) {
    die("app.conf not found.\n");
}
foreach (file($appConfFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (strpos($line, '=') !== false) {
        list($key, $value) = explode('=', $line, 2);
        $appConf[trim($key)] = trim($value);
    }
}
// ------------------------------
// Load fields.conf (290 fields)
// ------------------------------
$fieldsConfFile = __DIR__ . "/config/fields.conf";
if (!file_exists($fieldsConfFile)) {
    die("fields.conf not found.\n");
}
$fields = array_map('trim', file($fieldsConfFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
if (count($fields) !== 294) {
    die("Expected 294 fields in fields.conf, found " . count($fields) . "\n");
}

// ------------------------------
// Connect to DB
// ------------------------------
try {
    $dsn = "mysql:host={$appConf['db_hostname']};dbname={$appConf['db_name']};charset=utf8mb4";
    $pdo = new PDO($dsn, $appConf['db_username'], $appConf['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);
} catch (PDOException $e) {
    die("DB Connection failed: " . $e->getMessage() . "\n");
}

// ------------------------------
// Process files
// ------------------------------
$dataFolder = rtrim($appConf['data_file_folder'], '/');
$processedFolder = rtrim($appConf['processed_file_folder'], '/');
$IIC_id = $appConf['IIC_identifier'];
$IOG_id = $appConf['IOG_identifier'];
$iic_rates = buildRatesTree($pdo, 'iic');
$iog_rates = buildRatesTree($pdo, 'iog');
foreach (glob("$dataFolder/*.txt") as $filePath) {
    echo "Processing file: $filePath\n";
    $handle = fopen($filePath, 'r');
    if (!$handle) {
        echo "Could not open file: $filePath\n";
        continue;
    }
	$partner_type = array ('','');
	$ICX = '';
	$ANS = '';
    while (($line = fgets($handle)) !== false) {
        $row = str_getcsv(trim($line));
        if (count($row) !== 290) {
            echo "Skipping line with invalid column count.\n";
            continue;
        }

        // Extract timestamp from column 38 (index 37)
        $timestamp = $row[37];
        $dateStr = DateTime::createFromFormat('YmdHisu', $timestamp);
		
        if (!$dateStr) {
            echo "Invalid timestamp: $timestamp\n";
            continue;
        }
        $dateFormatted  = $dateStr->format('Y_m_d');
		$monthlyDateStr = $dateStr->format('Y_m');
		
        // Determine table prefix
        $prefix = null;
        if ($row[25] === $IIC_id) {
            $prefix = "IIC";
        } elseif ($row[43] === $IOG_id) {
            $prefix = "IOG";
        } else {
            continue; // Skip row if neither matches
        }

        $tableName = "cdr_" . strtolower($prefix) . "_$dateFormatted";

        // Ensure table exists
        ensureTableExists($pdo, $tableName, $fields, __DIR__ . "/config/sample.sql");
	$called_party = $row[49];
	$row[292]=NULL;
	$row[293]=NULL;
		if ($prefix === "IIC"){
			$row[290]=iicAnsNameMapping($row[31]);
			if($row[2]=='S'){
				$rateDetails=rateBuilder($row[49], $iic_rates);
				if($rateDetails['match']=='true'){
					$billed_duration = calculateSeconds($row[17], $rateDetails['result']['pulse']);
					$row[291] = $billed_duration;
					$row[292] = $rateDetails['result']['rate_id'];
					$row[293] = round($rateDetails['result']['y_rate'] * $billed_duration/60 ,2);
				}
				else {
					echo "Rates not found. Writing to log file";
					$row[291]=iicBillable($row[17]);
				}
			}
			else $row[291]=$row[17];
				
			$ICX = $row[44];
			$ANS = $row[290];
		} 
		else if ($prefix === "IOG"){
			$row[290]=iogAnsNameMapping($row[48]);
			if($row[2]=='S'){
				$dn = substr($row[49], 2); 
				$rateDetails=rateBuilder($dn, $iog_rates);
				if($rateDetails['match']=='true'){
                          		$billed_duration = calculateSeconds($row[17], $rateDetails['result']['pulse']);
                                   	$row[291] = $billed_duration;
					$row[292] = $rateDetails['result']['rate_id'];
					$row[293] = round($rateDetails['result']['y_rate'] * $billed_duration/60 ,2);
				}
				else {
					echo "Rates not found. Writing to log file";
					$row[291]=iogBillable($row[17]);
				}
			}
			else $row[291]=$row[17];
				
			$ICX = $row[26];
			$ANS = $row[290];
		}
	// deleting unnecessary rows
	for($k=125;$k<289;$k++) $row[$k]=NULL;		
        // Insert row
        try {
            $placeholders = implode(',', array_fill(0, count($fields), '?'));
            $sql = "INSERT INTO `$tableName` (`" . implode("`,`", $fields) . "`) VALUES ($placeholders)";
	    $row = replaceEmptyWithNull($row);
	    $row = truncateRowIfF($row);
            $stmt = $pdo->prepare($sql);
            if($stmt->execute($row)){
				if($row[2]=='S'){
					$monthlyTableName = "monthly_" . strtolower($prefix) . "_$monthlyDateStr";
					$partner_type[0] = $ICX;
					$partner_type[1] = $ANS;
					//populateMonthlyTable($pdo, $partner_type, $monthlyTableName, $row[17], $row[291]);
				}
			}
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) {
                echo "Duplicate row skipped.\n";
            } else {
                throw $e;
            }
        }
    }
    fclose($handle);

    // Move processed file
    $targetDir = "$processedFolder/$dateFormatted";
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0777, true);
    }
    rename($filePath, "$targetDir/" . basename($filePath, '.txt') . ".done");
}

function truncateRowIfF(array $row): array {
    if (isset($row[2]) && $row[2] === 'F') {
        $indices = [48, 49, 50, 30, 31, 32, 33];
        foreach ($indices as $i) {
            if (isset($row[$i]) && is_string($row[$i])) {
                if (strlen($row[$i]) > 30) {
                    $row[$i] = substr($row[$i], 0, 30);
		//  echo "Value of element is unacceptable: index = $i value = {$row[$i]}";
                }
            }
        }
    }
    return $row;
}
function replaceEmptyWithNull(array $data): array {
    foreach ($data as $key => $value) {
        if ($value === '' || $value === null) {
            $data[$key] = null;
        }
    }
    return $data;
}


function iicBillable(float $value): int {
    $intPart = floor($value);              // integer part
    $decimalPart = $value - $intPart;      // fractional part

    if ($decimalPart > 0.1) {
        return $intPart + 1;               // round up
    } else {
        return $intPart;                   // round down
    }
}

function iogBillable(float $value): int {
    $intPart = floor($value);              // integer part
    $decimalPart = $value - $intPart;      // fractional part

    if ($decimalPart > 0.1) {
        $intPart = $intPart + 1;               // round up
    }
	
	if ($intPart % 15 === 0) {
        return $intPart; // already divisible
    }
    // move up to next multiple of 15
    return $intPart + (15 - ($intPart % 15));
}

function iogAnsNameMapping($ingress_call_info_calling_party){
	$configFile = __DIR__ . '/config/iog_ans_prefix.conf';

    // Load CSV config into associative array
    $ans_mapping = [];
    if (($handle = fopen($configFile, 'r')) !== false) {
        while (($data = fgetcsv($handle)) !== false) {
            // Expecting each row like: key,value
            if (count($data) >= 2) {
                $key = trim($data[0]);
                $value = trim($data[1]);
                $ans_mapping[$key] = $value;
            }
        }
        fclose($handle);
    }

    // Get first 6 characters of $row[31]
    $prefix5 = substr($ingress_call_info_calling_party, 0, 5);
	$prefix6 = substr($ingress_call_info_calling_party, 0, 6);

    // Check if it exists in mapping
    if (isset($ans_mapping[$prefix5])) {
        $ans_name = $ans_mapping[$prefix5];
    }
	else if (isset($ans_mapping[$prefix6])) {
        $ans_name = $ans_mapping[$prefix6];
    }
	else $ans_name = 'Unknown';
	
	return $ans_name;
}

function iicAnsNameMapping($ingress_call_info_called_party){
	$configFile = __DIR__ . '/config/iic_ans_prefix.conf';

    // Load CSV config into associative array
    $ans_mapping = [];
    if (($handle = fopen($configFile, 'r')) !== false) {
        while (($data = fgetcsv($handle)) !== false) {
            // Expecting each row like: key,value
            if (count($data) >= 2) {
                $key = trim($data[0]);
                $value = trim($data[1]);
                $ans_mapping[$key] = $value;
            }
        }
        fclose($handle);
    }

    // Get first 6 characters of $row[31]
    $prefix6 = substr($ingress_call_info_called_party, 0, 6);

    // Check if it exists in mapping
    if (isset($ans_mapping[$prefix6])) {
        $ans_name = $ans_mapping[$prefix6];
    }
	else $ans_name = 'Unknown';
	
	return $ans_name;
}
function populateMonthlyTable(PDO $pdo, array $partner_type, string $monthlyTableName, float $duration, float $billable_duration)
{
    // 1. Check if table exists, create if not
    $stmt = $pdo->prepare("SHOW TABLES LIKE :tbl");
    $stmt->execute([':tbl' => $monthlyTableName]);
    if ($stmt->rowCount() === 0) {
        $createSQL = "
            CREATE TABLE `$monthlyTableName` (
                id INT AUTO_INCREMENT PRIMARY KEY,
                partner_type TINYINT(1) NOT NULL,
                partner_name VARCHAR(40) NOT NULL,
                monthly_duration FLOAT NOT NULL,
		monthly_billable_duration FLOAT NOT NULL,
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ";
        $pdo->exec($createSQL);
    }

    // 3. Process first partner_type[0]
    updateOrInsertPartner($pdo, $monthlyTableName, 0, $partner_type[0], $duration, $billable_duration);

    // 4. Process second partner_type[1]
    updateOrInsertPartner($pdo, $monthlyTableName, 1, $partner_type[1], $duration, $billable_duration);
}

/**
 * Update existing partner record or insert a new one
 */
function updateOrInsertPartner(PDO $pdo, string $table, int $type, string $name, float $duration, $billable_duration)
{
    // Check if record exists
    $stmt = $pdo->prepare("SELECT monthly_duration, monthly_billable_duration FROM `$table` WHERE partner_name = :name LIMIT 1");
    $stmt->execute([':name' => $name]);

    if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // Update existing record
        $newDuration = $row['monthly_duration'] + $duration;
	$newBillableDuration = $row['monthly_billable_duration'] + $billable_duration;
        $update = $pdo->prepare("UPDATE `$table` SET
		monthly_duration = :duration, 
		monthly_billable_duration = :billable_duration
		WHERE partner_name = :name");
        $update->execute([':duration' => $newDuration, 'billable_duration' => $newBillableDuration, ':name' => $name]);
    } else {
        // Insert new record
        $insert = $pdo->prepare("INSERT INTO `$table` (partner_type, partner_name, monthly_duration, monthly_billable_duration) 
                                 VALUES (:type, :name, :duration, :billable_duration)");
        $insert->execute([':type' => $type, ':name' => $name, ':duration' => $duration, ':billable_duration' => $billable_duration]);
    }
}

function ensureTableExists(PDO $pdo, string $tableName, array $fields, string $sampleSqlFile)
{
    $exists = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($tableName))->fetch();
    if ($exists) return;

    if (!file_exists($sampleSqlFile)) {
        die("sample.sql not found.\n");
    }

    $columns = [];
    foreach (file($sampleSqlFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $parts = preg_split('/\s+/', trim($line));
        if (count($parts) >= 2) {
            $colName = $parts[0];
            $colType = $parts[1];
            $default = isset($parts[2]) ? "DEFAULT " . $parts[2] : "";
            $columns[] = "`$colName` $colType $default";
        }
    }

    // Add auto-increment id
    array_unshift($columns, "`id` INT AUTO_INCREMENT PRIMARY KEY");

    // Unique keys
    $columns[] = "UNIQUE KEY `unique_ingress` (`ingress_call_info_sip_call_id`)";
//    $columns[] = "UNIQUE KEY `unique_egress` (`egress_call_info_sip_call_id`)";

    $sql = "CREATE TABLE `$tableName` (\n" . implode(",\n", $columns) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($sql);
}
