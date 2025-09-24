<?php
// Database connection
$dsn = "mysql:host=localhost;dbname=webcdr;charset=utf8mb4";
$user = "webcdr";
$pass = "@lpha7\$Igm@1";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage() . PHP_EOL);
}

// Step 1: Ask for YYYY_MM
echo "Enter table suffix (format YYYY_MM): ";
$tableSuffix = trim(fgets(STDIN));

// Validate format
if (!preg_match('/^\d{4}_(0[1-9]|1[0-2])$/', $tableSuffix)) {
    die("Invalid format. Please use YYYY_MM (e.g., 2025_09)" . PHP_EOL);
}

// Step 2: Ask for direction
echo "Enter direction (1 = iic, 2 = iog): ";
$directionInput = trim(fgets(STDIN));

if ($directionInput !== "1" && $directionInput !== "2") {
    die("Invalid input. Must be 1 (iic) or 2 (iog)." . PHP_EOL);
}

$direction = ($directionInput === "1") ? "iic" : "iog";

// Step 3: Build table name
$tableName = "wtl_cdr_{$direction}_{$tableSuffix}";

// Step 4: Check if table exists
$stmt = $pdo->prepare("SHOW TABLES LIKE :tableName");
$stmt->execute([':tableName' => $tableName]);

if ($stmt->rowCount() === 0) {
    die("Table '$tableName' does not exist in database." . PHP_EOL);
}

echo "✅ Table '$tableName' exists!" . PHP_EOL;

// Step 5: Ask for integer ID
echo "Enter an integer ID to query: ";
$idValue = trim(fgets(STDIN));

if (!ctype_digit($idValue)) {
    die("Invalid input. Must be an integer." . PHP_EOL);
}

// Step 6: Query table with provided ID
$sql = "SELECT 
            conversation_time AS actual_duration,
            vios_billable_duration AS billable_duration,
            ans_time,
            end_time,
            caller_number,
            called_number,
	    icx_tgid
        FROM $tableName
        WHERE id = :id";

$stmt = $pdo->prepare($sql);
$stmt->execute([':id' => $idValue]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    die("No record found with ID $idValue in table $tableName." . PHP_EOL);
}

// Step 7: Convert timestamps (GMT+6)
function formatTimestamp($unixTime) {
    if (!$unixTime) return null;
    $dt = new DateTime("@$unixTime"); // UTC by default
    $dt->setTimezone(new DateTimeZone("Asia/Dhaka")); // GMT+6
    return $dt->format("Y-m-d H:i:s");
}

$ansTime = formatTimestamp($row['ans_time']);
$endTime = formatTimestamp($row['end_time']);

// Step 8: Print output
echo PHP_EOL . "📞 Call Record:" . PHP_EOL;
echo "Actual Duration   	: " . $row['actual_duration'] . PHP_EOL;
echo "Billable Duration 	: " . $row['billable_duration'] . PHP_EOL;
echo "Answer Time       	: " . ($ansTime ?? 'N/A') . PHP_EOL;
echo "Call End Time     	: " . ($endTime ?? 'N/A') . PHP_EOL;
echo "A party Number    	: " . $row['caller_number'] . PHP_EOL;
echo "B party Number    	: " . $row['called_number'] . PHP_EOL;
echo "ICX Trunk Group		: " . $row['icx_tgid'] . PHP_EOL;;
