<?php
class Database {
    protected $conn;

    public function __construct() {
        $envPath = __DIR__ . '/../.env';
        $env = file_exists($envPath) ? parse_ini_file($envPath) : [];

        $host = getenv('HOST') ?: ($_ENV['HOST'] ?? ($_SERVER['HOST'] ?? ($env['HOST'] ?? '')));
        $port = (int)(getenv('PORT') ?: ($_ENV['PORT'] ?? ($_SERVER['PORT'] ?? ($env['PORT'] ?? 21203))));
        $db   = getenv('DB')   ?: ($_ENV['DB']   ?? ($_SERVER['DB']   ?? ($env['DB']   ?? '')));
        $user = getenv('USER') ?: ($_ENV['USER'] ?? ($_SERVER['USER'] ?? ($env['USER'] ?? '')));
        $pass = getenv('PASS') ?: ($_ENV['PASS'] ?? ($_SERVER['PASS'] ?? ($env['PASS'] ?? '')));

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