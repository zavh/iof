<?php
// config_loader.php
function load_config($file_path) {
    $config = [];
    if (!file_exists($file_path)) {
        die("Config file not found: " . htmlspecialchars($file_path));
    }
    $lines = file($file_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $config[trim($key)] = trim($value);
        }
    }
    return $config;
}

function get_db_connection($config) {
    $mysqli = new mysqli(
        $config['db_hostname'],
        $config['db_username'],
        $config['db_password'],
        $config['db_name']
    );
    if ($mysqli->connect_error) {
        die("Database connection failed: " . $mysqli->connect_error);
    }
    return $mysqli;
}

function get_db_pdo($config) {
	try {
		$dsn = "mysql:host={$config['db_hostname']};dbname={$config['db_name']};charset=utf8mb4";
		$pdo = new PDO($dsn, $config['db_username'], $config['db_password'], [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
		]);
		return $pdo;
	} catch (PDOException $e) {
		die("DB Connection failed: " . $e->getMessage() . "\n");
	}
}

function get_webcdr_db_pdo($config) {
	try {
		$dsn = "mysql:host={$config['db_hostname']};dbname={$config['webcdr_name']};charset=utf8mb4";
		$pdo = new PDO($dsn, $config['webcdr_username'], $config['webcdr_password'], [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
		]);
		return $pdo;
	} catch (PDOException $e) {
		die("DB Connection failed: " . $e->getMessage() . "\n");
	}
}
?>

