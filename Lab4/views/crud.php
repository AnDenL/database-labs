<?php
$crudSortUrl = function (string $col) use ($baseUri, $currentSort, $currentDir): string {
    $q = $_GET;
    unset($q['edit']);
    $q['sort'] = $col;
    $q['dir']  = ($currentSort === $col && $currentDir === 'ASC') ? 'DESC' : 'ASC';
    return $baseUri . '?' . http_build_query($q);
};

$crudArrow = function (string $col) use ($currentSort, $currentDir): string {
    if ($currentSort !== $col) return '';
    return $currentDir === 'ASC' ? ' ▲' : ' ▼';
};

$activeView = $viewSwitcher['current'] ?? null;
$resetUri   = $activeView !== null ? $baseUri . '?view=' . urlencode($activeView) : $baseUri;

$describeRow = function (array $row) use ($columns): string {
    $parts = [];
    foreach ($columns as $field => $meta) {
        if ($meta['is_pk'] || $meta['is_auto'] || $meta['is_blob'] || $field === 'actual') {
            continue;
        }
        $val = trim((string)($row[$field] ?? ''));
        if ($val !== '') {
            $parts[] = $meta['label'] . ': ' . $val;
        }
        if (count($parts) >= 2) {
            break;
        }
    }
    return $parts ? implode(', ', $parts) : 'обраний запис';
};
?>
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="stylesheet" href="/styles.css">
</head>
<body>
    <?php include 'menu.php'; ?>

    <?php if (!empty($error)): ?>
        <div class="alert-error">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($viewSwitcher['views'])): ?>
        <form method="get" action="<?= $baseUri ?>" style="display: flex; gap: 10px; align-items: center; max-width: 500px; padding: 12px; margin-top: 15px;">
            <label for="view_select" style="font-weight: 600; white-space: nowrap;">Представлення (VIEW):</label>
            <select name="view" id="view_select" onchange="this.form.submit()">
                <?php foreach ($viewSwitcher['views'] as $vName): ?>
                    <?php $vTitle = $viewSwitcher['meta'][$vName]['title'] ?? $vName; ?>
                    <option value="<?= htmlspecialchars($vName) ?>" <?= $activeView === $vName ? 'selected' : '' ?>>
                        <?= htmlspecialchars($vTitle) ?> (<?= htmlspecialchars($vName) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    <?php endif; ?>

    <?php if (empty($readOnly)): ?>
        <h2><?= $edit_data ? 'Редагувати запис' : 'Додати новий запис' ?></h2>
        <form method="post" action="<?= $baseUri ?>/save" enctype="multipart/form-data">
            <div class="form-group">
                <?php if ($edit_data): ?>
                    <input type="hidden" name="<?= htmlspecialchars($primaryKey) ?>" value="<?= (int)$edit_data[$primaryKey] ?>">
                <?php endif; ?>

                <?php foreach ($columns as $field => $meta): ?>
                    <?php if ($meta['is_pk'] || $meta['is_auto']) continue; ?>
                    <?php if (!empty($meta['is_blob'])): ?>
                        <label><?= htmlspecialchars($meta['label']) ?>:</label>
                        <input
                            type="file"
                            name="<?= htmlspecialchars($field) ?>"
                            accept="image/*"
                            onchange="previewPhoto(this, 'preview_<?= htmlspecialchars($field) ?>')"
                        >
                        <?php
                            $hasExisting = !empty($edit_data[$field]);
                            $existingSrc = '';
                            if ($hasExisting) {
                                $info = @getimagesizefromstring($edit_data[$field]);
                                $mime = $info['mime'] ?? 'image/jpeg';
                                $existingSrc = "data:{$mime};base64," . base64_encode($edit_data[$field]);
                            }
                        ?>
                        <div style="display: flex; align-items: center; gap: 12px; margin-top: 6px;">
                            <img
                                id="preview_<?= htmlspecialchars($field) ?>"
                                src="<?= $existingSrc ?>"
                                alt="Фото"
                                style="width: 72px; height: 72px; object-fit: cover; border-radius: 8px; border: 1px solid #ccc; <?= $hasExisting ? '' : 'display: none;' ?>"
                            >
                            <?php if ($hasExisting): ?>
                                <label style="font-weight: normal; cursor: pointer;">
                                    <input type="checkbox" name="delete_<?= htmlspecialchars($field) ?>" value="1"> Видалити поточне фото
                                </label>
                            <?php endif; ?>
                        </div>
                    <?php elseif ($field === 'actual'): ?>
                        <label><?= htmlspecialchars($meta['label']) ?>:</label>
                        <select name="actual" required>
                            <?php $curActual = (int)($edit_data['actual'] ?? 1); ?>
                            <option value="1" <?= $curActual === 1 ? 'selected' : '' ?>>Так (активне)</option>
                            <option value="0" <?= $curActual === 0 ? 'selected' : '' ?>>Ні (неактивне / логічно вилучене)</option>
                        </select>
                    <?php else: ?>
                        <label><?= htmlspecialchars($meta['label']) ?>:</label>
                        <input
                            type="<?= $meta['input_type'] ?>"
                            name="<?= htmlspecialchars($field) ?>"
                            placeholder="<?= htmlspecialchars($meta['label']) ?>"
                            value="<?= htmlspecialchars((string)($edit_data[$field] ?? '')) ?>"
                            <?= isset($meta['min'])     ? 'min="'       . $meta['min']     . '"' : '' ?>
                            <?= isset($meta['max'])     ? 'max="'       . $meta['max']     . '"' : '' ?>
                            <?= isset($meta['step'])    ? 'step="'      . $meta['step']    . '"' : '' ?>
                            <?= isset($meta['max_len']) ? 'maxlength="' . $meta['max_len'] . '"' : '' ?>
                            <?= $meta['required'] ? 'required' : '' ?>
                        >
                    <?php endif; ?>
                <?php endforeach; ?>

                <div style="margin-top: 10px;">
                    <button type="submit"><?= $edit_data ? 'Зберегти зміни' : 'Додати' ?></button>
                    <?php if ($edit_data): ?>
                        <a href="<?= $baseUri ?>" style="margin-left: 10px;">Скасувати</a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
        <hr>
    <?php endif; ?>

    <h2><?= htmlspecialchars($pageTitle) ?></h2>

    <form method="get" action="<?= $baseUri ?>" style="display: flex; gap: 10px; align-items: center; max-width: 500px; padding: 12px;">
        <?php if ($activeView !== null): ?>
            <input type="hidden" name="view" value="<?= htmlspecialchars($activeView) ?>">
        <?php endif; ?>
        <input type="text" name="q" placeholder="Пошук по всіх полях..." value="<?= htmlspecialchars($search) ?>">
        <button type="submit">Знайти</button>
        <?php if ($search !== ''): ?>
            <a href="<?= htmlspecialchars($resetUri) ?>">Скинути</a>
        <?php endif; ?>
    </form>

    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
            <tr>
                <?php foreach ($columns as $field => $meta): ?>
                    <?php if ($meta['is_pk'] || $meta['is_auto']) continue; ?>
                    <th><a href="<?= htmlspecialchars($crudSortUrl($field)) ?>" style="color: inherit; text-decoration: none;"><?= htmlspecialchars($meta['label']) ?><?= $crudArrow($field) ?></a></th>
                <?php endforeach; ?>

                <?php if (empty($readOnly)): ?>
                    <th>Дії</th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($items)): ?>
                <tr>
                    <td colspan="<?= count($columns) + (empty($readOnly) ? 1 : 0) ?>" style="text-align: center;">
                        Записів не знайдено.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($items as $row): ?>
                <tr>
                    <?php foreach ($columns as $field => $meta): ?>
                        <?php if ($meta['is_pk'] || $meta['is_auto']) continue; ?>
                        <?php if (!empty($meta['is_blob'])): ?>
                            <td>
                                <?php if (!empty($row[$field])): ?>
                                    <?php
                                        $info = @getimagesizefromstring($row[$field]);
                                        $mime = $info['mime'] ?? 'image/jpeg';
                                    ?>
                                    <img src="data:<?= $mime ?>;base64,<?= base64_encode($row[$field]) ?>"
                                         alt="Фото"
                                         style="width: 54px; height: 54px; object-fit: cover; border-radius: 50%; border: 1px solid #ccc;">
                                <?php else: ?>
                                    <span style="color: #888; font-size: 13px;">—</span>
                                <?php endif; ?>
                            </td>
                        <?php elseif ($field === 'actual'): ?>
                            <td><?= (int)($row[$field] ?? 0) === 1 ? 'Так (1)' : 'Ні (0)' ?></td>
                        <?php else: ?>
                            <td><?= htmlspecialchars((string)($row[$field] ?? '—')) ?></td>
                        <?php endif; ?>
                    <?php endforeach; ?>

                    <?php if (empty($readOnly)): ?>
                        <?php $confirmLabel = $describeRow($row); ?>
                        <td>
                            <a href="<?= $baseUri ?>?edit=<?= (int)$row[$primaryKey] ?>">Редагувати</a> |
                            <form method="post" action="<?= $baseUri ?>/delete" class="inline-form"
                                  onsubmit='return confirm(<?= json_encode("Ви дійсно бажаєте видалити запис ({$confirmLabel})?", JSON_UNESCAPED_UNICODE) ?>)'>
                                <input type="hidden" name="id" value="<?= (int)$row[$primaryKey] ?>">
                                <button type="submit" class="btn-delete">Видалити</button>
                            </form>
                        </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <script>
        function previewPhoto(input, previewId) {
            const preview = document.getElementById(previewId);
            if (!preview || !input.files || !input.files[0]) return;
            const file = input.files[0];
            if (!file.type.startsWith('image/')) {
                alert('Оберіть файл зображення (JPG, PNG, WEBP).');
                input.value = '';
                preview.style.display = 'none';
                return;
            }
            preview.src = URL.createObjectURL(file);
            preview.style.display = 'block';
        }

        document.addEventListener('DOMContentLoaded', () => {
            const searchForm = document.querySelector('form[method="get"][action="<?= $baseUri ?>"]');
            if (searchForm) {
                searchForm.addEventListener('submit', (e) => {
                    const qInput = searchForm.querySelector('input[name="q"]');
                    if (qInput) {
                        qInput.value = qInput.value.trim();
                        if (qInput.value === '') {
                            e.preventDefault();
                            alert('Введіть текст для пошуку (порожній запит або пробіли не відправляються).');
                            qInput.focus();
                        }
                    }
                });
            }

            const crudForm = document.querySelector('form[method="post"][action="<?= $baseUri ?>/save"]');
            if (crudForm) {
                crudForm.addEventListener('submit', (e) => {
                    const forbidden = /(--|\/\*|\bUNION\s+SELECT\b|\bDROP\s+TABLE\b)/i;
                    const inputs = crudForm.querySelectorAll('input[type="text"], input[type="number"], input[type="date"]');

                    for (const inp of inputs) {
                        const trimmed = inp.value.trim();
                        inp.value = trimmed;

                        if (inp.hasAttribute('required') && trimmed === '') {
                            e.preventDefault();
                            alert(`Поле "${inp.placeholder || inp.name}" не може бути порожнім або складатися з пробілів.`);
                            inp.focus();
                            return;
                        }
                        if (forbidden.test(trimmed)) {
                            e.preventDefault();
                            alert(`Поле "${inp.placeholder || inp.name}" містить заборонені символи або фрагменти SQL-коду.`);
                            inp.focus();
                            return;
                        }
                    }
                });
            }
        });
    </script>

    <?php include 'footer.php'; ?>
</body>
</html>
