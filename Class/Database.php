<?php
class Database {
    protected $conn;

    public function __construct() {
        $envFile = __DIR__ . "/../.env";
        $env = file_exists($envFile) ? parse_ini_file($envFile) : [];

        foreach (['HOST', 'PORT', 'DB_PORT', 'DB', 'USER', 'PASS'] as $key) {
            if (!isset($env[$key]) || $env[$key] === '') {
                $val = getenv($key);
                if ($val !== false && $val !== '') {
                    $env[$key] = $val;
                }
            }
        }

        $host = $env['HOST'] ?? '';
        $port = isset($env['DB_PORT']) ? (int)$env['DB_PORT'] : (isset($env['PORT']) ? (int)$env['PORT'] : 21203);
        $db   = $env['DB'] ?? '';
        $user = $env['USER'] ?? '';
        $pass = $env['PASS'] ?? '';

        $caCertPath = __DIR__ . '/ca.pem';

        $this->conn = mysqli_init();
        if (file_exists($caCertPath)) {
            $this->conn->ssl_set(NULL, NULL, $caCertPath, NULL, NULL);
        }
        $this->conn->real_connect($host, $user, $pass, $db, $port, NULL, MYSQLI_CLIENT_SSL);

        if ($this->conn->connect_errno) {
            die("Database connection failed: " . $this->conn->connect_error);
        }
    }

    public function getConnection() {
        return $this->conn;
    }
}
?>