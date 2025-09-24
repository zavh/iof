<?php
// Example: database credentials
$dsn = "mysql:host=localhost;dbname=webcdr;charset=utf8mb4";
$username = "webcdr";
$password = "@lpha7\$Igm@1";

try {
    // Create PDO connection
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);

    // Query the table
    $stmt = $pdo->query("SELECT id, vios_duration as duration, called_number, outgoing_route_id FROM wtl_cdr_iic_2025_08");
    $iog_rates = buildRatesTree($pdo, 'iog');
    $iic_rates = buildRatesTree($pdo, 'iic');
    // Process results
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $calledNumber = $row['called_number'];
	$duration = $row['duration'];
        $rateDetails = rateBuilder($calledNumber, $iic_rates);
	if($rateDetails['match']=='true'){
		$billed_duration = calculateSeconds($row['duration'], $rateDetails['result']['pulse']);
		echo "
		Dialed Number: {$row['called_number']}, 
		Destination: {$rateDetails['result']['name']},
		Destination Code: {$rateDetails['result']['destination_code']},
		Actual Duration: {$row['duration']}, 
		Billable duration: $billed_duration,
		Pulse: {$rateDetails['result']['pulse']},
		Rate ID: {$rateDetails['result']['rate_id']}
		\n";
	}
	else 
		echo "Write log file if rate missing \n";
    }

} catch (PDOException $e) {
    echo "Database error: " . $e->getMessage();
    exit;
}

function buildRatesTree(PDO $pdo, string $direction): array {
    // Sanitize table name
    $table = "webcdr_".$direction."_rates";

    // Fetch data
    $sql = "SELECT id, destination, destination_code, x_rate, y_rate, pulse FROM $table";
    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $tree = [];

    foreach ($rows as $row) {
        $code = $row['destination_code'];
        $node = &$tree;

        // Traverse character by character of destination_code
	foreach (str_split($code) as $digit) {
		if (!isset($node['children'][$digit])) {
			$node['children'][$digit] = [];
		}
                $node = &$node['children'][$digit];
	}

        // At leaf node, store row data
        $node = [
            'id' => $row['id'],
            'name' => $row['destination'],
            'destination_code' => $row['destination_code'],
            'x_rate' => (float)$row['x_rate'],
            'y_rate' => (float)$row['y_rate'],
            'pulse' => $row['pulse']
        ];
    }

    return $tree;
}
//Calculate pulse based duration in seconds
function calculateSeconds(float $duration, string $pulse): int {
    // Split pulse into initial and increment
    list($initial, $increment) = array_map('intval', explode('/', $pulse));

    // If duration is less than or equal to initial, return initial
    if ($duration <= $initial) {
        return $initial;
    }

    // Otherwise, round up to nearest increment step
    $extra = $duration - $initial;
    $steps = ceil($extra / $increment);

    return $initial + ($steps * $increment);
}

// --- Build the tree ---
function rateBuilder($inputNumber, $tree){
	$ratematch = ['match' => 'false', 'result' => NULL];
	$result = findBestMatch($tree, $inputNumber);
	if ($result) {
    		$ratematch['match']  = true;
    		$ratematch['result'] = $result;	
	} else {
    		echo "No matching prefix found.\n";
	}
	return $ratematch;
}
// --- Search for best match ---
function findBestMatch($tree, $number) {
    $node = $tree;
    $bestMatch = null;

    foreach (str_split($number) as $digit) {
        if (!isset($node['children'][$digit])) {
            break;
        }
        $node = $node['children'][$digit];
        if (isset($node['name'])) {
            $bestMatch = [
                'name' => $node['name'],
                'x_rate'   => $node['x_rate'],
                'y_rate'   => $node['y_rate'],
		'pulse'    => $node['pulse'],
		'destination_code' => $node['destination_code'],
		'rate_id' => $node['id']
            ];
        }
    }
    return $bestMatch;
}

