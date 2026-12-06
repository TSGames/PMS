<?php

/**
 * Class pms_db_class
 * Manages database operations using SQLite3.
 */
class pms_db_class {
    private ?SQLite3 $connection = null; // Database connection instance
    private $db_name; // Name of the database
    private $valid = false; // Flag indicating if the connection is valid

    /**
     * Connects to a specified SQLite3 database.
     *
     * @param string $db The name of the database to connect to. Defaults to 'default'.
     * @return bool True on successful connection, False otherwise.
     */
    public function connect(string $db): bool {
        try {
            $this->connection = new SQLite3("/var/db/" . ($db == null ? "default" : $db) . ".sqlite");
            if ($this->connection) {
                // Set busy timeout to 10 seconds (10000 milliseconds) to prevent database locked errors
                $this->connection->busyTimeout(10000);
                // Enable WAL mode for better concurrency
                $this->connection->exec('PRAGMA journal_mode=WAL;');
                $this->valid = true;
                return true; // Return true on successful connection
            }
        } catch (PDOException $e) {
            error_log("Connection error: " . $e->getMessage()); // Log the error
        }
        return false; // Return false if connection fails
    }

    /**
     * Initializes the database schema and optionally populates it with initial data.
     *
     * @param bool $withData If True, initializes the database with sample data. Defaults to False.
     * @return bool True if initialization is successful, False otherwise.
     */
    public function init($withData = false) {
        if ($this->connection) {
            $result = $this->connection->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='cat'");
            if (!$result) {
                $result = $this->connection->exec(file_get_contents(__DIR__ . "/.db_layout.sql"));
                $this->valid = !!$result;
            } else {
                // Es gibt keine Migrationsverwaltung - eine bereits laufende
                // Installation bekommt eine seit ihrer Einrichtung
                // hinzugekommene Tabelle nur so mit. entrypoint.sh ruft
                // init() bei jedem Containerstart auf, ein Update greift
                // also beim naechsten Neustart. IF NOT EXISTS macht das
                // fuer eine frische Installation zu einem harmlosen No-Op.
                $this->connection->exec("CREATE TABLE IF NOT EXISTS item_views (id INTEGER PRIMARY KEY AUTOINCREMENT, item INTEGER, time INTEGER)");
                $this->connection->exec("CREATE INDEX IF NOT EXISTS idx_item_views_item_time ON item_views(item, time)");
                $this->connection->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, user INTEGER, endpoint TEXT UNIQUE, p256dh TEXT, auth TEXT, created INTEGER)");
                $this->connection->exec("CREATE TABLE IF NOT EXISTS modules (id TEXT PRIMARY KEY, active INTEGER NOT NULL DEFAULT 0, version TEXT)");
                $this->connection->exec("CREATE TABLE IF NOT EXISTS module_access (user INTEGER NOT NULL, module TEXT NOT NULL, PRIMARY KEY (user, module))");
                $this->connection->exec("CREATE TABLE IF NOT EXISTS weekly_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, period_start INTEGER, period_end INTEGER, created INTEGER, visitors_total INTEGER, data TEXT)");
            }
            if($withData) {
                $result = $this->connection->querySingle("SELECT * FROM config WHERE id='1'");
                if(!$result) {
                    $password = substr(bin2hex(random_bytes(20)), 0,  20);
                    error_log("Initial admin password: " . $password);
                    file_put_contents("/var/db/.init_password", $password);
                    $this->connection->exec(str_replace('$PASSWORD', $this->escape(password_hash($password, PASSWORD_DEFAULT)), file_get_contents(__DIR__ . "/.db_data.sql")));
                }
            }
            return $this->valid;
        } else {
            error_log('db not connected');
        }
    }

    /**
     * Checks if the database connection is valid.
     *
     * @return bool True if the connection is valid, False otherwise.
     */
    public function valid() {
        return $this->valid;
    }

    /**
     * Fetches a single row from a result set as an array.
     *
     * @param SQLite3Result $result The result set to fetch from.
     * @return array An associative array representing the fetched row, or an empty array if no more rows are available.
     */
    public function fetch(SQLite3Result $result): array {
        return $result->fetchArray(SQLITE3_NUM);
    }

    /**
     * Fetches all rows from a result set as objects.
     *
     * @param SQLite3Result $result The result set to fetch from.
     * @return array An array of objects representing the fetched rows, or an empty array if no more rows are available.
     */
    public function fetchAllObject(SQLite3Result $result): array {
        $collector = [];
        while(true) {
            $data = $result->fetchArray(SQLITE3_ASSOC);
            if($data === false) {
                return $collector;
            }
            $collector[] = (object)$data;
        }
    }

    /**
     * Fetches a single row from a result set as an object.
     *
     * @param SQLite3Result $result The result set to fetch from.
     * @return object|bool An object representing the fetched row, or False if no more rows are available.
     */
    public function fetchObject(SQLite3Result $result): object|bool {
        $data = $result->fetchArray(SQLITE3_ASSOC);
        if($data === false) {
            return false;
        }
        return (object)$data;
    }

    /**
     * Executes a SQL query and returns the result.
     *
     * @param string $sql The SQL query to execute.
     * @return SQLite3Result|bool The result of the query, or False on failure.
     */
    public function query(string $sql): SQLite3Result|bool {
        if (!$this->connection) return false;
        try {
            $result = $this->connection->query($sql);
            if($result === false) {
                error_log($this->error());
                return false;
            }
            return $result;
        } catch (\Exception $e) {
            error_log("SQL ERROR: " . $e->getMessage());
            error_log("QUERY: " . $sql);
            return false;
        }
    }

    /**
     * Executes a SQL statement and returns the result.
     *
     * @param string $sql The SQL statement to execute.
     * @return SQLite3Result|bool The result of the execution, or False on failure.
     */
    public function exec(string $sql): SQLite3Result|bool {
        if (!$this->connection) return false;
        try {
            return $this->connection->exec($sql);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Prepares a statement so values can be bound instead of concatenated.
     *
     * @param string $sql SQL statement with named or positional placeholders.
     * @return SQLite3Stmt|false The prepared statement, or False on failure.
     */
    public function prepare(string $sql): \SQLite3Stmt|false {
        if (!$this->connection) return false;
        try {
            return $this->connection->prepare($sql);
        } catch (\Exception $e) {
            error_log("SQL PREPARE ERROR: " . $e->getMessage());
            error_log("QUERY: " . $sql);
            return false;
        }
    }

    /**
     * Returns the last error message from the database connection.
     *
     * @return string The last error message, or an empty string if no error occurred.
     */
    public function error(): string {
        return $this->connection->lastErrorMsg();
    }

    /**
     * Lists all tables in the database that are not system tables.
     *
     * @return SQLite3Result|bool A result set containing the names of the tables.
     */
    public function list_tables(): SQLite3Result|bool {
        return $this->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
    }

    /**
     * Escapes a string for use in an SQL query.
     *
     * @param ?string $str The string to escape.
     * @return string The escaped string.
     */
    public function escape(?string $str, $strip = true): string {
        return $this->connection->escapeString($strip ? stripslashes($str) : $str);
    }

    /**
     * Returns the last insert row ID from the database connection.
     *
     * @return mixed The last insert row ID, or Null if no rows were inserted.
     */
    public function lastInsertId() {
        return $this->fetch($this->query("SELECT last_insert_rowid();"))[0];
    }
}

$pms_db_connection = new pms_db_class();
$pms_db_connection->connect($db_databasename);

/**
 * Eine Zeile eines Ergebnisses als Objekt.
 *
 * Der bevorzugte Name fuer neuen Code. Fuer den Altbestand gibt es
 * darunter zusaetzlich die mysqli_*-Namen.
 */
function pms_fetch_object($link): object|bool {
    global $pms_db_connection;
    return $link instanceof SQLite3Result ? $pms_db_connection->fetchObject($link) : false;
}

/** Zahl der Zeilen eines Ergebnisses. */
function pms_num_rows($link): int {
    global $pms_db_connection;
    return $link instanceof SQLite3Result ? count($pms_db_connection->fetchAllObject($link)) : 0;
}

/**
 * Kompatibilitaet fuer Inhalte aus der Datenbank.
 *
 * PMS lief frueher auf MySQL. Redaktionelle Inhalte koennen deshalb
 * [php]-Bloecke enthalten, die mysqli_fetch_object() und Verwandte rufen -
 * make_dynamic() fuehrt sie per eval() aus. Diese Aufrufe stehen in der
 * Datenbank, nicht im Quelltext, und bleiben bei einer Suche im Code
 * unsichtbar.
 *
 * Die Namen werden nur belegt, wenn die mysqli-Erweiterung fehlt. Ist sie
 * geladen, gibt es die echten Funktionen bereits; sie zu ueberschreiben
 * wuerde das Laden der gesamten Website mit "Cannot redeclare function"
 * abbrechen (BEFUNDE B19).
 *
 * Fuer neuen Code sind pms_fetch_object() und pms_num_rows() gedacht.
 */
if (!extension_loaded('mysqli')) {
    function mysqli_fetch_object($link) {
        return pms_fetch_object($link);
    }

    function mysqli_num_rows($link) {
        return pms_num_rows($link);
    }

    function mysqli_fetch_assoc($link) {
        $row = pms_fetch_object($link);
        return $row === false ? null : (array)$row;
    }

    function mysqli_fetch_array($link) {
        $row = pms_fetch_object($link);
        if ($row === false) {
            return null;
        }
        $assoc = (array)$row;
        return array_merge($assoc, array_values($assoc));
    }

    function mysqli_free_result($link) {
        if ($link instanceof SQLite3Result) {
            $link->finalize();
        }
        return true;
    }
}

/**
 * Executes a SQL query and returns the result.
 *
 * @param string $query The SQL query to execute.
 * @return SQLite3Result|bool The result of the query, or Null on failure.
 */
function pms_query(string $query): SQLite3Result|bool {
    global $pms_db_connection;
    $maxRetries = 3; // Maximum number of retries
    $attempt = 0;

    // Optimize query execution by ensuring it is efficient
    $query = trim($query); // Remove unnecessary whitespace

    while ($attempt < $maxRetries) {
        $result = $pms_db_connection->query($query);
        if ($result !== false) {
            return $result; // Return the result if successful
        }
        $attempt++;
        usleep(100000); // Wait for 100ms before retrying
    }
    return false; // Return false if all attempts fail
}

/**
 * Fetches a value from the database based on specified parameters.
 *
 * @param string $typ The type of data to fetch.
 * @param null|int|string $id The ID of the data to fetch.
 * @param string $what The column(s) to retrieve.
 * @param int $caching Cache flag (not used).
 * @param string $field The field name to match against.
 * @param string $where_add Additional WHERE clause conditions.
 * @return ?string The fetched value, or an empty string if no data is found.
 */
function from_db(string $typ, null|int|string $id, string $what, int $caching = 1, string $field = "id", string $where_add = ""): ?string {
    global $pms_db_prefix;
    global $pms_db_connection;

    $do = "SELECT " . $what . " FROM " . $pms_db_prefix . $typ . " WHERE " . $field . " = '" . $pms_db_connection->escape($id) . "'" . $where_add . " LIMIT 1;";
    if ($result = $pms_db_connection->query($do)) {
        $link = $result->fetchArray(SQLITE3_NUM);
        return $link[0];
    }

    return "";
}

/**
 * Updates the database schema to a specified version.
 *
 * @param bool $do If True, performs the update. Defaults to False.
 * @param int $last_version The last known version of the database schema.
 * @param string $pms_db_prefix Database prefix (not used).
 * @param string $file Path to the SQL file containing updates.
 * @param mixed $connection Database connection instance (not used).
 * @return array An array with two elements: the number of queries executed and the total number of queries attempted.
 */
function update_engine(bool $do = false, int $last_version = 0, string $pms_db_prefix = "", string $file = "update.sql", $connection = NULL): array {
    global $pms_db_connection;
    if ($connection) $pms_db_connection = $connection;
    $update = str_replace("#table", $pms_db_prefix, @file_get_contents($file));
    $update = explode("#Update Start", $update);
    $a_count = 0;
    $b_count = 0;

    if ($do) {
        $file = fopen("update_sql.log", "w+");
        fwrite($file, "Starting Database Update... (Last Version $last_version)");
    }

    foreach ($update as $query) {
        $temp = explode("\n", $query);
        for ($i = 0; $i < count($temp); $i++) {
            if (substr($temp[$i], 0, 9) == "#Version ") {
                if (substr($temp[$i], 9) > $last_version) {
                    if ($do) fwrite($file, "\n\nRunning Update for Version " . substr($temp[$i], 9) . "...");
                    unset($temp[$i]);
                    $query = explode("#Update End", implode("\n", $temp));
                    if ($do) {
                        $query = explode(";", $query[0]);
                        for ($i = 0; $i < count($query); $i++) {
                            if (!$query[$i] || ctype_space($query[$i])) continue;
                            $result = $pms_db_connection->query($query[$i]);
                            if (!$result) fwrite($file, "\nError while executing command '" . trim($query[$i]) . "':\n" . $pms_db_connection->error());
                            $a_count += $result;
                            $b_count++;
                        }
                    } else {
                        $a_count++;
                    }
                }
            }
        }
    }

    if ($do) {
        fclose($file);
        return array($a_count, $b_count);
}

    return array($a_count, 0);
}

?>
