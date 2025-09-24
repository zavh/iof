<?php

function buildRatesTree(PDO $pdo, string $direction): array {
    // Sanitize table name
    $table = "igw_".$direction."_rates";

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
    // Round milliseconds: <100ms down, >=100ms up
    $fraction = $duration - floor($duration);
    if ($fraction < 0.1) {
        $duration = floor($duration);
    } else {
        $duration = ceil($duration);
    }

    // Split pulse into initial and increment
    list($initial, $increment) = array_map('intval', explode('/', $pulse));

    // If rounded duration is 0, return 0
    if ($duration == 0) {
        return 0;
    }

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

