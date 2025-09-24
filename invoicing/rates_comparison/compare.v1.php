<?php
require 'config_loader.php';
require 'btrc_rate_tree.php';

// Check CLI argument
if ($argc < 2) {
    fwrite(STDERR, "Usage: php " . $argv[0] . " input.csv\n");
    exit(1);
}

$inputFile = $argv[1];
if (!file_exists($inputFile)) {
    fwrite(STDERR, "Error: File $inputFile not found.\n");
    exit(1);
}

// Build output file name
$pathInfo   = pathinfo($inputFile);
$outputFile = $pathInfo['dirname'] . '/' . $pathInfo['filename'] . '_output.csv';

// Load config and rates
$config = load_config(__DIR__ . '/app.conf');
$pdo = get_webcdr_db_pdo($config);
$btrc_rates = buildRatesTree($pdo, 'iog');

// Open CSV input & output
if (($handle = fopen($inputFile, "r")) === false) {
    fwrite(STDERR, "Error: Cannot open $inputFile\n");
    exit(1);
}

if (($out = fopen($outputFile, "w")) === false) {
    fwrite(STDERR, "Error: Cannot write to $outputFile\n");
    exit(1);
}

$headerPrinted = false;

while (($row = fgetcsv($handle)) !== false) {
    // Ensure row has at least 2 columns
    if (count($row) < 2) {
        continue;
    }

    $prefix = $row[1]; // 2nd field
    $query = rateBuilder($prefix, $btrc_rates);

    // Print header once
    if (!$headerPrinted) {
        fputcsv($out, ["col1","col2","col3","col4","name","y_rate","destination_code","pulse"]);
        $headerPrinted = true;
    }

    if ($query['match'] == 'true') {
        $rate = $query['result'];
        $outputRow = array_merge(
            $row,
            [
                $rate['name'] ?? 'NULL',
                $rate['y_rate'] ?? 'NULL',
                $rate['destination_code'] ?? 'NULL',
                $rate['pulse'] ?? 'NULL'
            ]
        );
    } else {
        // Not matched → keep input row, append NULLs
        $outputRow = array_merge(
            $row,
            ['NULL', 'NULL', 'NULL', 'NULL']
        );
    }

    fputcsv($out, $outputRow);
}

fclose($handle);
fclose($out);

echo "Output saved to $outputFile\n";

