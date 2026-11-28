<?php
declare(strict_types=1);

function ident(string $name): string {
    return '`' . str_replace('`', '``', $name) . '`';
}

function is_valid_id(mixed $raw): bool {
    if (!is_string($raw) && !is_int($raw)) {
        return false;
    }
    $val = trim((string)$raw);
    return $val !== '' && ctype_digit($val) && (int)$val > 0;
}

function get_db_views(mysqli $dbc): array {
    $rows = db_all(
        $dbc,
        'SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
    );
    return array_column($rows, 'TABLE_NAME');
}

function db_run(mysqli $dbc, string $sql, string $types = '', array $params = []): mysqli_stmt {
    $stmt = mysqli_prepare($dbc, $sql);
    if ($params) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    return $stmt;
}

function db_all(mysqli $dbc, string $sql, string $types = '', array $params = []): array {
    $stmt = db_run($dbc, $sql, $types, $params);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

function db_one(mysqli $dbc, string $sql, string $types = '', array $params = []): ?array {
    return db_all($dbc, $sql, $types, $params)[0] ?? null;
}

function db_exec(mysqli $dbc, string $sql, string $types = '', array $params = []): int {
    $stmt     = db_run($dbc, $sql, $types, $params);
    $affected = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    return $affected;
}

function redirect(string $uri, ?string $error = null): void {
    header('Location: ' . $uri . ($error !== null ? '?error=' . urlencode($error) : ''));
    exit;
}

function get_str(string $key, string $default = ''): string {
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? $v : $default;
}

const BLOB_TYPES = [
    MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB,
];

const INT_RANGES = [
    MYSQLI_TYPE_TINY     => ['-128', '127', '255'],
    MYSQLI_TYPE_SHORT    => ['-32768', '32767', '65535'],
    MYSQLI_TYPE_INT24    => ['-8388608', '8388607', '16777215'],
    MYSQLI_TYPE_LONG     => ['-2147483648', '2147483647', '4294967295'],
    MYSQLI_TYPE_LONGLONG => ['-9223372036854775808', '9223372036854775807', '18446744073709551615'],
];

function get_table_schema(mysqli $dbc, string $tableName, array $labels = []): array {
    $res    = mysqli_query($dbc, 'SELECT * FROM ' . ident($tableName) . ' LIMIT 0');
    $fields = mysqli_fetch_fields($res);
    mysqli_free_result($res);

    $rawSchema = [];

    foreach ($fields as $f) {
        $isUnsigned = (bool)($f->flags & MYSQLI_UNSIGNED_FLAG);
        $isAuto     = (bool)($f->flags & MYSQLI_AUTO_INCREMENT_FLAG);
        $isPk       = (bool)($f->flags & MYSQLI_PRI_KEY_FLAG);
        $isBlob     = in_array($f->type, BLOB_TYPES, true) && $f->charsetnr === 63;
        $isInt      = array_key_exists($f->type, INT_RANGES);
        $isDecimal  = in_array($f->type, [MYSQLI_TYPE_DECIMAL, MYSQLI_TYPE_NEWDECIMAL], true);
        $isFloat    = in_array($f->type, [MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE], true);

        $bindType = $isInt ? 'i' : (($isDecimal || $isFloat) ? 'd' : 's');

        $inputType = match (true) {
            $isBlob                       => 'file',
            $f->type === MYSQLI_TYPE_DATE => 'date',
            $bindType !== 's'             => 'number',
            default                       => 'text',
        };

        $min = $max = $step = null;

        if ($isInt) {
            [$signedMin, $signedMax, $unsignedMax] = INT_RANGES[$f->type];
            $step = '1';
            $min  = $isUnsigned ? '0' : $signedMin;
            $max  = $isUnsigned ? $unsignedMax : $signedMax;
        } elseif ($isDecimal) {
            $scale     = (int)$f->decimals;
            $intDigits = $f->length - ($scale > 0 ? $scale + 1 : 0) - ($isUnsigned ? 0 : 1);
            $intPart   = $intDigits > 0 ? str_repeat('9', $intDigits) : '0';
            $maxVal    = $scale > 0 ? $intPart . '.' . str_repeat('9', $scale) : $intPart;

            $step = $scale > 0 ? '0.' . str_repeat('0', $scale - 1) . '1' : '1';
            $min  = $isUnsigned ? '0' : '-' . $maxVal;
            $max  = $maxVal;
        } elseif ($isFloat) {
            $step = 'any';
            $min  = $isUnsigned ? '0' : null;
        }

        $maxLen = ($bindType === 's' && !$isBlob && $f->type !== MYSQLI_TYPE_DATE && $f->length > 0)
            ? max(1, intdiv((int)$f->length, 4))
            : null;

        $rawSchema[$f->name] = [
            'type'       => $bindType,
            'input_type' => $inputType,
            'is_pk'      => $isPk,
            'is_auto'    => $isAuto,
            'is_blob'    => $isBlob,
            'min'        => $min,
            'max'        => $max,
            'step'       => $step,
            'max_len'    => $maxLen,
            'required'   => !$isBlob && !$isAuto && !$isPk && (bool)($f->flags & MYSQLI_NOT_NULL_FLAG),
            'label'      => $labels[$f->name] ?? ucfirst(str_replace('_', ' ', $f->name)),
        ];
    }

    if (!$labels) {
        return $rawSchema;
    }

    $ordered = [];
    foreach ($rawSchema as $col => $meta) {
        if ($meta['is_pk'] || $meta['is_auto']) {
            $ordered[$col] = $meta;
        }
    }
    foreach (array_keys($labels) as $col) {
        if (isset($rawSchema[$col])) {
            $ordered[$col] = $rawSchema[$col];
        }
    }
    return $ordered;
}

function render_page(
    mysqli $dbc,
    string $tableName,
    string $primaryKey,
    string $pageTitle,
    string $baseUri,
    array $labels = [],
    bool $readOnly = false,
    array $viewSwitcher = []
): void {
    $tbl         = ident($tableName);
    $pk          = $primaryKey !== '' ? ident($primaryKey) : '';
    $edit_id     = 0;
    $edit_data   = null;
    $items       = [];
    $columns     = [];
    $error       = get_str('error') ?: null;
    $hasSearch   = isset($_GET['q']);
    $search      = trim(get_str('q'));
    $currentSort = $primaryKey;
    $currentDir  = 'DESC';

    if (!$readOnly && isset($_GET['edit'])) {
        if (!is_valid_id($_GET['edit'])) {
            $error = 'Ідентифікатор запису не пройшов валідацію.';
        } else {
            $edit_id = (int)trim((string)$_GET['edit']);
        }
    }

    if ($hasSearch && $search === '') {
        $error = 'Пошуковий запит не може бути порожнім або складатися лише з пробілів.';
    }

    try {
        $columns        = get_table_schema($dbc, $tableName, $labels);
        $fields_to_show = array_keys($labels);

        if ($edit_id > 0 && $pk !== '') {
            $selectCols = $fields_to_show
                ? implode(', ', array_map('ident', array_unique([$primaryKey, ...$fields_to_show])))
                : '*';
            $edit_data = db_one($dbc, "SELECT $selectCols FROM $tbl WHERE $pk = ? LIMIT 1", 'i', [$edit_id]);
            if ($edit_data === null) {
                $error = 'Обраний запис не знайдено.';
            }
        }

        $defaultSort = array_key_exists($primaryKey, $columns)
            ? $primaryKey
            : (string)(array_key_first($columns) ?? '');

        $sort        = get_str('sort', $defaultSort);
        $currentSort = array_key_exists($sort, $columns) ? $sort : $defaultSort;
        $currentDir  = strtoupper(get_str('dir')) === 'ASC' ? 'ASC' : 'DESC';

        $where  = '';
        $params = [];
        if ($search !== '') {
            $like  = '%' . addcslashes($search, '%_\\') . '%';
            $conds = [];
            foreach ($columns as $col => $meta) {
                if (!$meta['is_blob'] && !$meta['is_pk'] && !$meta['is_auto']) {
                    $conds[]  = 'CAST(' . ident($col) . ' AS CHAR) LIKE ?';
                    $params[] = $like;
                }
            }
            if ($conds) {
                $where = 'WHERE ' . implode(' OR ', $conds);
            }
        }

        $orderBy = $currentSort !== '' ? 'ORDER BY ' . ident($currentSort) . " $currentDir" : '';

        $items = db_all(
            $dbc,
            "SELECT * FROM $tbl $where $orderBy",
            str_repeat('s', count($params)),
            $params
        );
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        http_response_code(500);
        $error = 'Помилка роботи з базою даних.';
    }

    require 'views/crud.php';
}

function auto_save(mysqli $dbc, string $tableName, string $primaryKey, string $back): void {
    try {
        $schema = get_table_schema($dbc, $tableName);
        $id     = 0;

        if (isset($_POST[$primaryKey]) && $_POST[$primaryKey] !== '') {
            if (!is_valid_id($_POST[$primaryKey])) {
                redirect($back, 'Ідентифікатор запису не пройшов валідацію.');
            }
            $id = (int)trim((string)$_POST[$primaryKey]);
        }

        $data = [];

        foreach ($schema as $col => $meta) {
            if ($meta['is_pk'] || $meta['is_auto']) {
                continue;
            }

            if ($meta['is_blob']) {
                $file = $_FILES[$col] ?? null;
                if ($file && $file['error'] === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])) {
                    if (@getimagesize($file['tmp_name']) === false) {
                        redirect($back, "Файл у полі '{$meta['label']}' не є зображенням.");
                    }
                    $data[$col] = ['s', file_get_contents($file['tmp_name'])];
                } elseif ($id === 0 || ($_POST['delete_' . $col] ?? '') === '1') {
                    $data[$col] = ['s', null];
                }
                continue;
            }

            $raw = trim((string)($_POST[$col] ?? ''));
            if ($meta['required'] && $raw === '') {
                redirect($back, "Поле '{$meta['label']}' є обов'язковим і не може містити лише пробіли.");
            }

            if ($raw === '') {
                $data[$col] = [$meta['type'], null];
                continue;
            }

            if ($meta['type'] === 'i') {
                if (preg_match('/^-?\d+$/', $raw) !== 1) {
                    redirect($back, "Поле '{$meta['label']}' має містити ціле число.");
                }
                $val = (int)$raw;
                if ($meta['min'] !== null && $val < (int)$meta['min']) {
                    redirect($back, "Значення поля '{$meta['label']}' не може бути меншим за {$meta['min']}.");
                }
                if ($meta['max'] !== null && $val > (int)$meta['max']) {
                    redirect($back, "Значення поля '{$meta['label']}' перевищує допустиме.");
                }
                $data[$col] = ['i', $val];
            } elseif ($meta['type'] === 'd') {
                $normalized = str_replace(',', '.', $raw);
                if (preg_match('/^-?\d+(\.\d+)?$/', $normalized) !== 1) {
                    redirect($back, "Поле '{$meta['label']}' має містити коректне число.");
                }
                $val = (float)$normalized;
                if ($meta['min'] !== null && $val < (float)$meta['min']) {
                    redirect($back, "Значення поля '{$meta['label']}' не може бути меншим за {$meta['min']}.");
                }
                $data[$col] = ['d', $val];
            } elseif ($meta['input_type'] === 'date') {
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                    redirect($back, "Поле '{$meta['label']}' має містити коректну дату.");
                }
                $data[$col] = ['s', $raw];
            } else {
                if ($meta['max_len'] !== null && mb_strlen($raw) > $meta['max_len']) {
                    redirect($back, "Поле '{$meta['label']}' перевищує максимальну довжину ({$meta['max_len']} символів).");
                }
                $data[$col] = ['s', $raw];
            }
        }

        $names  = array_map('ident', array_keys($data));
        $types  = '';
        $values = [];
        foreach ($data as [$t, $v]) {
            $types   .= $t;
            $values[] = $v;
        }

        if ($id > 0) {
            $set      = implode(', ', array_map(fn($n) => "$n = ?", $names));
            $sql      = 'UPDATE ' . ident($tableName) . " SET $set WHERE " . ident($primaryKey) . ' = ? LIMIT 1';
            $types   .= 'i';
            $values[] = $id;
        } else {
            $marks = implode(', ', array_fill(0, count($names), '?'));
            $sql   = 'INSERT INTO ' . ident($tableName) . ' (' . implode(', ', $names) . ") VALUES ($marks)";
        }

        db_exec($dbc, $sql, $types, $values);
        redirect($back);
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        redirect($back, 'Помилка збереження: ' . ($e->getCode() === 1062 ? 'такий запис вже існує!' : 'не вдалося зберегти дані.'));
    }
}

function handle_delete(mysqli $dbc, string $tableName, string $primaryKey, string $back, array $childRefs = []): void {
    if (!is_valid_id($_POST['id'] ?? null)) {
        redirect($back, 'Ідентифікатор для видалення не пройшов валідацію.');
    }
    $id = (int)trim((string)$_POST['id']);

    try {
        foreach ($childRefs as [$childTable, $childCol, $refTitle]) {
            $check = db_one(
                $dbc,
                'SELECT COUNT(*) AS cnt FROM ' . ident($childTable) . ' WHERE ' . ident($childCol) . ' = ?',
                'i',
                [$id]
            );
            if ((int)($check['cnt'] ?? 0) > 0) {
                redirect($back, "Вилучення заборонено: запис використовується в таблиці «{$refTitle}»! Спочатку видаліть пов'язані записи або переведіть об'єкт у стан «Неактивний».");
            }
        }

        $affected = db_exec(
            $dbc,
            'DELETE FROM ' . ident($tableName) . ' WHERE ' . ident($primaryKey) . ' = ? LIMIT 1',
            'i',
            [$id]
        );
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());

        $userMessage = match (true) {
            $e->getCode() === 1451 => 'Неможливо видалити запис, оскільки він використовується в операціях!',
            $e->getCode() === 1644 => 'Неможливо видалити активний запис (спрацював тригер захисту цілісності)!',
            default                => 'Не вдалося видалити запис.',
        };

        redirect($back, $userMessage);
    }

    redirect($back, $affected === 0 ? 'Запис не знайдено або вже видалено.' : null);
}

function render_links(?string $value, string $baseUri, string $fallback = '—', bool $isList = false): string {
    $items = array_filter(array_map('trim', $isList ? explode(',', (string)$value) : [(string)$value]), 'strlen');

    if (!$items) {
        return htmlspecialchars($fallback);
    }

    $links = array_map(
        fn($item) => '<a href="' . htmlspecialchars($baseUri . '?q=' . urlencode($item)) . '" class="subtle-link">'
                   . htmlspecialchars($item) . '</a>',
        $items
    );
    return implode(', ', $links);
}
