<?php
//==============================================================================
if (!defined('MYSQL_MAINT_FUNCT_DEFINED')):
//==============================================================================

function escape_mysql_identifier($identifier)
{
    return '`' . str_replace('`', '``', (string) $identifier) . '`';
}

//==============================================================================
/*
Function normalize_sql_delimiters

This function strips down an SQL script containing DELIMETER blocks to the
raw SQL.
*/
//==============================================================================

function normalize_sql_delimiters($sql_script)
{
    $delimiter = ';';
    $statements = [];
    $buffer = '';

    $lines = preg_split("/\r\n|\n|\r/", (string) $sql_script);
    foreach ($lines as $line) {
        $trimmed = trim($line);

        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }

        if (preg_match('/^DELIMITER\s+(\S+)\s*$/i', $trimmed, $matches)) {
            if (trim($buffer) !== '') {
                $statements[] = trim($buffer) . ';';
                $buffer = '';
            }
            $delimiter = $matches[1];
            continue;
        }

        $buffer .= $line . "\n";

        if ($delimiter !== '' && str_ends_with(rtrim($line), $delimiter)) {
            $stmt = substr(rtrim($buffer), 0, -strlen($delimiter));
            $stmt = trim($stmt);
            if ($stmt !== '') {
                $statements[] = $stmt . ';';
            }
            $buffer = '';
        }
    }

    if (trim($buffer) !== '') {
        $statements[] = trim($buffer) . ';';
    }

    return implode("\n\n", $statements);
}

//==============================================================================
/*
Function load_site_db_context

This function returns the DB name and DB connection, given the site and the ID
of the database. The following parameters are passed:

$local_site_dir - Site path as defined in the IT services database.

$db_sub_path    - Database sub-path as defined in the IT services database.

$need_its_db    - (default false) - set true if a connection to the IT Services
                  database is also required.

The required information is returned as an array.
*/
//==============================================================================

function load_site_db_context($local_site_dir, $db_sub_path, $need_its_db = false)
{
    global $www_root_dir;

    if (!empty($www_root_dir)) {
        include("$www_root_dir/$local_site_dir/mysql_connect.php");
    }
    else {
        include(__DIR__ . '/../mysql_connect.php');
    }
     if (!isset($sub_path_lookup[$db_sub_path])) {
        return false;
    }

    // Make the DB connection.
    $dbid = $sub_path_lookup[$db_sub_path];
    $db = db_connect($dbid);
    if (!$db) {
        return false;
    }

    // Get the DB name according to whether on local host or online site.
    $dbname = (!empty($www_root_dir)) ? ($dbinfo[$dbid][0] ?? '') : ($dbinfo[$dbid][1] ?? '');
    if ($dbname === '') {
        return false;
    }

    // Return the information as an array.
    $context = [
        'db'     => $db,
        'dbname' => $dbname,
        'db_its' => null,
    ];
    if ($need_its_db) {
        $context['db_its'] = itservices_db_connect();
    }
    return $context;
}

//==============================================================================
/*
Function generate_table_dump

This function generates an SQL script to regenerate a given table, much like
that in the output from the mysqldump command. The SQL script is returned as
a string.

The following parameters are passed:-

$db         - Link to the connected database

$table      - Name of the table

$options    - (optional) - Add the following array elements for options:
              'batch_size' => n     - where n is the number of rows to group
                                      together in an INSERT statement.
              'struct_only' => true - to create the dump for the table
                                      structure only (i.e. no data).

Return - Table dump SQL script.
*/
//==============================================================================

function generate_table_dump($db, $table, $options = [])
{
    $sql_script = '';
    $batch_size = max(1, (int) ($options['batch_size'] ?? 200));
    $safe_table = escape_mysql_identifier($table);

    try {
        $result = mysqli_query($db, "SHOW CREATE TABLE {$safe_table}");
    }
    catch (Exception $e) {
        return false;
    }

    if (!$result) {
        return false;
    }

    $row = mysqli_fetch_row($result);
    mysqli_free_result($result);

    if (empty($row[1])) {
        return false;
    }

    // Add DROP TABLE and CREATE TABLE statements.
    $sql_script .= "DROP TABLE IF EXISTS {$safe_table};\n";
    $sql_script .= $row[1] . ";\n\n";

    if (!empty($options['struct_only'])) {
        return $sql_script;
    }

    // Retrieve all rows from the table.
    $result = mysqli_query($db, "SELECT * FROM {$safe_table}");
    if (!$result) {
        return false;
    }

    // Loop through rows and construct INSERT statements.
    $num_fields = mysqli_num_fields($result);
    $rows = [];

    while ($row = mysqli_fetch_row($result)) {
        $row_values = [];
        for ($i = 0; $i < $num_fields; $i++) {
            if ($row[$i] === null) {
                $row_values[] = 'NULL';
            }
            else {
                $escaped_value = mysqli_real_escape_string($db, (string) $row[$i]);
                $row_values[] = "'" . $escaped_value . "'";
            }
        }
        $rows[] = '(' . implode(', ', $row_values) . ')';

        // End of batch reached - output INSERT statement.
        if (count($rows) >= $batch_size) {
            $sql_script .= "INSERT INTO {$safe_table} VALUES \n" . implode(", \n", $rows) . ";\n";
            $rows = [];
        }
    }

    // Output INSERT statement for any residual rows.
    if (!empty($rows)) {
        $sql_script .= "INSERT INTO {$safe_table} VALUES \n" . implode(", \n", $rows) . ";\n";
    }

    mysqli_free_result($result);
    return $sql_script;
}

//==============================================================================

function save_local_sql_dump($dbname, $filename, $sql_script)
{
    global $site_mysql_backup_dir;

    include(__DIR__ . '/common_pathdefs.php');

    if (empty($site_mysql_backup_dir)) {
        return false;
    }

    $target_dir = $site_mysql_backup_dir . '/' . basename((string) $dbname);
    if (!is_dir($target_dir) && !mkdir($target_dir, 0775, true)) {
        return false;
    }

    return (file_put_contents($target_dir . '/' . $filename, $sql_script) !== false);
}

//==============================================================================
/*
Function dump_database

This function is called to back up a given database, given the site and the
database sub-path. The following parameters are passed:

$local_site_dir - Site path as defined in the IT services database.

$db_sub_path    - Database sub-path as defined in the IT services database.

$options        - (optional) - Add the following array elements for options:
                  'full'       => true - to include nosync tables in dump
                  'save_local' => true - to save a copy of the dump in the local
                                         MySQL backup directory, as well as
                                         returning it as a result.

Return - Database dump SQL script.
*/
//==============================================================================

function dump_database($local_site_dir, $db_sub_path, $options = [])
{
    $context = load_site_db_context($local_site_dir, $db_sub_path, true);
    if (!$context) {
        return false;
    }

    $db = $context['db'];
    $db_its = $context['db_its'];
    $dbname = $context['dbname'];
    $safe_dbname = escape_mysql_identifier($dbname);
    $table_col = 'Tables_in_' . $dbname;
    $sql_script = '';

    // Compile list of nosync tables.
    $nosync_tables = [];
    if (empty($options['full']) && $db_its) {
        $where_clause = 'site_path=? AND sub_path=?';
        $where_values = ['s', $local_site_dir, 's', $db_sub_path];
        $add_clause = 'ORDER BY table_name ASC';
        $query_result = mysqli_select_query($db_its, 'nosync_tables', '*', $where_clause, $where_values, $add_clause);
        if ($query_result) {
            while ($row = mysqli_fetch_assoc($query_result)) {
                $nosync_tables[] = $row['table_name'];
            }
        }
    }

    // Set up main query and add any exclusions for nosync tables.
    $table_col_raw = 'Tables_in_' . $dbname;
    $table_col_sql = escape_mysql_identifier($table_col_raw);
    $query = "SHOW FULL TABLES FROM {$safe_dbname} WHERE Table_Type='BASE TABLE'";
    foreach ($nosync_tables as $excluded_table) {
        $escaped_excluded = mysqli_real_escape_string($db, (string) $excluded_table);
        $query .= " AND {$table_col_sql} <> '{$escaped_excluded}'";
    }

    // Loop through tables to be backed up, creating the SQL dump.
    $query_result = mysqli_query($db, $query);
    if (!$query_result) {
        return false;
    }

    while ($row = mysqli_fetch_assoc($query_result)) {
        if (!isset($row[$table_col_raw])) {
            continue;
        }
        $table_dump = generate_table_dump($db, $row[$table_col_raw]);
        if ($table_dump === false) {
            mysqli_free_result($query_result);
            return false;
        }
        $sql_script .= $table_dump . "\n";
    }
    mysqli_free_result($query_result);

    // Save local copy of dump if required
    if (!empty($options['save_local'])) {
        save_local_sql_dump($dbname, 'db1.sql', $sql_script);
    }

    return $sql_script;
}

//==============================================================================
/*
Function dump_db_table

This function is called to back up a given database table, given the site and
the database sub-path. The following parameters are passed:

$local_site_dir - Site path as defined in the IT services database.

$db_sub_path    - Database sub-path as defined in the IT services database.

$table          - Name of the table.

$options        - (optional) - Add the following array elements for options:
                  'struct_only' => true - to create the dump for the table
                                          structure only (i.e. no data).
                  'save_local' => true  - to save a copy of the dump in the local
                                          MySQL backup directory, as well as
                                          returning it as a result.

Return - Table dump SQL script.
*/
//==============================================================================

function dump_db_table($local_site_dir, $db_sub_path, $table, $options = [])
{
    $context = load_site_db_context($local_site_dir, $db_sub_path, false);
    if (!$context) {
        return false;
    }

    $db = $context['db'];
    $dbname = $context['dbname'];

    // Generate dump
    $sql_script = generate_table_dump($db, $table, $options);
    if ($sql_script === false) {
        return false;
    }

    // Save local copy of dump if required
    if (!empty($options['save_local'])) {
        save_local_sql_dump($dbname, "table_{$table}.sql", $sql_script);
    }

    return $sql_script;
}

//==============================================================================
/*
Function import_db_dump

This function is called to import an SQL script into a given database, much
the same as would be done by the mysql command.

The following parameters are passed:-

$db         - Link to the connected database.

$sql_script - String containing the SQL script.
*/
//==============================================================================

function import_db_dump($db, $sql_script)
{
    $sql_script = normalize_sql_delimiters($sql_script);
    if (!mysqli_multi_query($db, $sql_script)) {
        error_log('import_db_dump initial query failed: ' . mysqli_error($db));
        return false;
    }

    do {
        if ($result = mysqli_store_result($db)) {
            mysqli_free_result($result);
        }
        if (mysqli_errno($db)) {
            error_log('import_db_dump statement error: ' . mysqli_error($db));
            return false;
        }
        if (!mysqli_more_results($db)) {
            break;
        }
        if (!mysqli_next_result($db)) {
            error_log('import_db_dump next_result error: ' . mysqli_error($db));
            return false;
        }
    } while (true);

    return true;
}

//==============================================================================
/*
Function update_database

This function is called to update a given database from an SQL script, given the
site and the database sub-path. The following parameters are passed:

$local_site_dir - Site path as defined in the IT services database.

$db_sub_path    - Database sub-path as defined in the IT services database.

$sql_script     - String containing the SQL script.
*/
//==============================================================================

function update_database($local_site_dir, $db_sub_path, $sql_script)
{
    $context = load_site_db_context($local_site_dir, $db_sub_path, false);
    if (!$context) {
        return false;
    }

    return import_db_dump($context['db'], $sql_script);
}

//==============================================================================
/*
Function import_table_from_csv

This function loads the data from a CSV file into a given DB table.
*/
//==============================================================================

function import_table_from_csv($db, $table, $input_file, $reset_table = false, $batch_size = 200)
{
    global $eol;

    $safe_table = escape_mysql_identifier($table);
    $batch_size = max(1, (int) $batch_size);

    if ($reset_table) {
        try {
            $query_result = mysqli_query($db, "SHOW CREATE TABLE {$safe_table}");
        }
        catch (Exception $e) {
            error_log('import_table_from_csv SHOW CREATE TABLE failed: ' . $e->getMessage());
            return false;
        }

        if (!$query_result) {
            error_log('import_table_from_csv SHOW CREATE TABLE error: ' . mysqli_error($db));
            return false;
        }

        $row = mysqli_fetch_row($query_result);
        mysqli_free_result($query_result);

        if (empty($row[1])) {
            return false;
        }

        if (!mysqli_query($db, "DROP TABLE IF EXISTS {$safe_table}")) {
            error_log('import_table_from_csv DROP TABLE error: ' . mysqli_error($db));
            return false;
        }

        if (!mysqli_query($db, $row[1])) {
            error_log('import_table_from_csv CREATE TABLE error: ' . mysqli_error($db));
            return false;
        }
    }

    $ifp = fopen($input_file, 'r');
    if (!$ifp) {
        error_log("import_table_from_csv unable to open file: {$input_file}");
        return false;
    }

    $headers = fgetcsv($ifp);
    if (!$headers || empty($headers)) {
        fclose($ifp);
        return false;
    }

    $field_list = implode(', ', array_map('escape_mysql_identifier', array_map('trim', $headers)));
    $expected_cols = count($headers);
    $rows = [];
    $ok = true;

    while (($values = fgetcsv($ifp)) !== false) {
        if (count($values) !== $expected_cols) {
            $ok = false;
            if (isset($eol)) {
                print("Column count mismatch importing into {$table}{$eol}");
            }
            continue;
        }

        $escaped_vals = [];
        foreach ($values as $value) {
            $escaped_vals[] = "'" . mysqli_real_escape_string($db, (string) $value) . "'";
        }
        $rows[] = '(' . implode(', ', $escaped_vals) . ')';

        if (count($rows) >= $batch_size) {
            $sql = "INSERT INTO {$safe_table} ({$field_list}) VALUES \n" . implode(", \n", $rows);
            if (!mysqli_query($db, $sql)) {
                $ok = false;
                error_log('import_table_from_csv INSERT error: ' . mysqli_error($db));
                if (isset($eol)) {
                    print("Unable to insert batch into {$table}{$eol}");
                }
            }
            $rows = [];
        }
    }

    if (!empty($rows)) {
        $sql = "INSERT INTO {$safe_table} ({$field_list}) VALUES \n" . implode(", \n", $rows);
        if (!mysqli_query($db, $sql)) {
            $ok = false;
            error_log('import_table_from_csv final INSERT error: ' . mysqli_error($db));
            if (isset($eol)) {
                print("Unable to insert final batch into {$table}{$eol}");
            }
        }
    }

    fclose($ifp);
    return $ok;
}

//==============================================================================
/*
Function export_table_to_csv

This function dumps the data from a given DB table into a CSV file.
*/
//==============================================================================

function export_table_to_csv($db, $table, $output_file, $where_clause = '')
{
    $query_result = mysqli_select_query($db, $table, '*', $where_clause, [], '');
    if (!$query_result) {
        error_log("export_table_to_csv query failed for table {$table}");
        return false;
    }

    $ofp = fopen($output_file, 'w');
    if (!$ofp) {
        mysqli_free_result($query_result);
        error_log("export_table_to_csv unable to open output file: {$output_file}");
        return false;
    }

    $field_info = mysqli_fetch_fields($query_result);
    $headers = [];
    foreach ($field_info as $field) {
        $headers[] = $field->name;
    }
    fputcsv($ofp, $headers);

    while ($row = mysqli_fetch_assoc($query_result)) {
        fputcsv($ofp, $row);
    }

    fclose($ofp);
    mysqli_free_result($query_result);
    return true;
}

//==============================================================================
/*
Function transfer_mysql_table_data

This function copies table data from one database to another. The destination
table is always initialised to a blank copy of the source table before copying
records.

The following parameters are passed:-
$db1          - Connection to source DB.
$db2          - Connection to dest DB.
$table        - Table being copied.
$select_query - Leave blank to copy whole table. Otherwise set to a select query
                to be applied to the table.
*/
//==============================================================================

function transfer_mysql_table_data($db1, $db2, $table, $select_query = '', $batch_size = 200)
{
    $safe_table = escape_mysql_identifier($table);
    $batch_size = max(1, (int) $batch_size);

    if (!mysqli_query($db2, "DROP TABLE IF EXISTS {$safe_table}")) {
        error_log('transfer_mysql_table_data DROP TABLE error: ' . mysqli_error($db2));
        return false;
    }

    $create_result = mysqli_query($db1, "SHOW CREATE TABLE {$safe_table}");
    if (!$create_result) {
        error_log('transfer_mysql_table_data SHOW CREATE TABLE error: ' . mysqli_error($db1));
        return false;
    }

    $create_row = mysqli_fetch_row($create_result);
    mysqli_free_result($create_result);

    if (empty($create_row[1])) {
        return false;
    }

    $create_sql = rtrim($create_row[1], ';');
    if (!mysqli_query($db2, $create_sql)) {
        error_log('transfer_mysql_table_data CREATE TABLE error: ' . mysqli_error($db2));
        return false;
    }

    if (empty($select_query)) {
        $select_query = "SELECT * FROM {$safe_table}";
    }

    $select_result = mysqli_query($db1, $select_query);
    if (!$select_result) {
        error_log('transfer_mysql_table_data SELECT error: ' . mysqli_error($db1));
        return false;
    }

    $field_list = '';
    $rows = [];
    $ok = true;

    while ($row = mysqli_fetch_assoc($select_result)) {
        if ($field_list === '') {
            $field_list = implode(', ', array_map('escape_mysql_identifier', array_keys($row)));
        }

        $value_list = [];
        foreach ($row as $value) {
            if ($value === null) {
                $value_list[] = 'NULL';
            }
            else {
                $value_list[] = "'" . mysqli_real_escape_string($db2, (string) $value) . "'";
            }
        }
        $rows[] = '(' . implode(', ', $value_list) . ')';

        if (count($rows) >= $batch_size) {
            $insert_query = "INSERT INTO {$safe_table} ({$field_list}) VALUES \n" . implode(", \n", $rows);
            if (!mysqli_query($db2, $insert_query)) {
                $ok = false;
                error_log('transfer_mysql_table_data INSERT error: ' . mysqli_error($db2));
            }
            $rows = [];
        }
    }

    if (!empty($rows)) {
        $insert_query = "INSERT INTO {$safe_table} ({$field_list}) VALUES \n" . implode(", \n", $rows);
        if (!mysqli_query($db2, $insert_query)) {
            $ok = false;
            error_log('transfer_mysql_table_data final INSERT error: ' . mysqli_error($db2));
        }
    }

    mysqli_free_result($select_result);
    return $ok;
}

//==============================================================================
define('MYSQL_MAINT_FUNCT_DEFINED',true);
endif;
//==============================================================================
