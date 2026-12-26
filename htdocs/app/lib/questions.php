<?php
declare(strict_types=1);

require_once APP_DIR . '/lib/storage.php';
require_once APP_DIR . '/llm/schemas.php';

// Database soal bersama: soal + gambar + data grafik terkonfirmasi, dipakai ulang semua pengguna.

function can_edit_question(array $q, array $user): bool
{
    return $user['is_admin'] || $q['createdById'] === $user['id'];
}

function question_view(array $q, array $user): array
{
    return [
        'id' => $q['id'],
        'task_type' => $q['taskType'],
        'name' => $q['name'],
        'prompt_text' => $q['promptText'],
        'image_url' => $q['imagePath'] ? '/api/questions/' . $q['id'] . '/image' : null,
        'extracted_data' => json_decode_or_null($q['extractedData']),
        'created_by_name' => $q['createdByName'] ?? null,
        'created_at' => iso($q['createdAt']),
        'created_at_text' => format_date($q['createdAt']),
        'can_edit' => can_edit_question($q, $user),
    ];
}

const QUESTION_SELECT = 'SELECT q.*, u.name AS createdByName FROM `question` q LEFT JOIN `user` u ON u.id = q.createdById';

function get_question(string $id): array
{
    $q = db_one(QUESTION_SELECT . ' WHERE q.id = ?', [$id]);
    if (!$q) throw new AppError('NOT_FOUND');
    return $q;
}

function get_editable_question(string $id, array $user): array
{
    $q = get_question($id);
    if (!can_edit_question($q, $user)) throw new AppError('QUESTION_FORBIDDEN');
    return $q;
}

/** Urutan alami: "Cambridge 9" sebelum "Cambridge 10". */
function list_questions(array $user, ?string $taskType = null): array
{
    $rows = $taskType
        ? db_all(QUESTION_SELECT . ' WHERE q.taskType = ?', [$taskType])
        : db_all(QUESTION_SELECT);
    usort($rows, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return array_map(fn($q) => question_view($q, $user), $rows);
}

/** sha1 data grafik bawaan sebelum dibetulkan (skema v5). Soal yang datanya sudah diubah pengguna tidak cocok, jadi tidak ditimpa. */
const OLD_QUESTION_DATA = [
    'Cambridge 15 Test 1 Task 1' => '7583955739a72007f851a5ebd2fa45fd16aca3ab',
    'Cambridge 15 Test 2 Task 1' => 'ea1824922fa006abded6664da74f765407fd9692',
    'Cambridge 16 Test 1 Task 1' => 'a74d1ca72dcdd4155a1c2b7fe45f5afd1b2bd75c',
    'Cambridge 16 Test 3 Task 1' => 'd81bf5297ef5224a8f3061b3c5578bac5ec87b66',
    'Cambridge 17 Test 1 Task 1' => '8f09edac951659919645096d3ade93b951411444',
    'Cambridge 17 Test 3 Task 1' => '20467367edfe04366ac4c14e06b7835faa3ccc0c',
    'Cambridge 17 Test 4 Task 1' => '669d2cdfa09a3d000f15f95ecc0d9b40a1a28663',
    'Cambridge 18 Test 1 Task 1' => '0746aab6535268e00ea65c0e0c9d1367ac4e1412',
    'Cambridge 18 Test 2 Task 1' => '68205617d52e04a652a00e114fb6e233a008153f',
    'Cambridge 18 Test 4 Task 1' => 'a27b0fd43ae3e6a0a8139b163b6546b2fb85300d',
    'Cambridge 19 Test 1 Task 1' => 'ba76fa66a631e0027ec32ed6801bee4b68df062a',
    'Cambridge 19 Test 2 Task 1' => 'd52a4b30824803ac22242f7b341da9dd272da593',
    'Cambridge 19 Test 3 Task 1' => '78ce40b1785bc9235b2490d15861e9aafc945064',
    'Cambridge 19 Test 4 Task 1' => 'ad2def6e5cd7e12f735323676c79a1e4806d61e0',
    'Cambridge 20 Test 3 Task 1' => '3201ef05478158c2995cacbefc0671114010609d',
    'Cambridge 21 Test 1 Task 1' => '975969fa2c9d990e95d4647c46ad0088a60e9ed1',
    'Cambridge 21 Test 2 Task 1' => '14caca88663575139ee75aab1d295bec9c5a8950',
];

function question_data_hash(array $data): string
{
    $sort = function (array &$a) use (&$sort): void {
        if (!array_is_list($a)) ksort($a);
        foreach ($a as &$v) if (is_array($v)) $sort($v);
    };
    $sort($data);
    return sha1(json_enc($data));
}

/** Ganti data grafik bawaan yang lama dengan yang sudah dibetulkan, termasuk salinannya di kiriman (dipakai saat nilai ulang). Aman diulang. */
function refresh_builtin_question_data(): int
{
    $new = array_column(json_decode(file_get_contents(APP_DIR . '/data/questions/questions.json'), true, 512, JSON_THROW_ON_ERROR), 'extracted_data', 'name');
    $n = 0;
    foreach (OLD_QUESTION_DATA as $name => $hash) {
        $q = db_one("SELECT id, extractedData FROM `question` WHERE taskType = 'task1_academic' AND name = ?", [$name]);
        if (!$q || !$q['extractedData'] || question_data_hash(json_decode($q['extractedData'], true)) !== $hash) continue;
        $json = json_enc($new[$name]);
        db_exec('UPDATE `submission` SET extractedData = ? WHERE questionId = ? AND extractedData = ?', [$json, $q['id'], $q['extractedData']]);
        db_update('question', ['extractedData' => $json, 'updatedAt' => now_utc()], ['id' => $q['id']]);
        $n++;
    }
    return $n;
}

/**
 * Impor soal bawaan dari app/data/questions (56 soal Cambridge 15–21). Soal yang namanya sudah ada dilewati.
 * Mengembalikan jumlah soal baru.
 */
function seed_questions(?string $createdById): int
{
    $dir = APP_DIR . '/data/questions';
    $items = json_decode(file_get_contents("$dir/questions.json"), true, 512, JSON_THROW_ON_ERROR);
    $created = 0;
    foreach ($items as $it) {
        if (db_one('SELECT id FROM `question` WHERE taskType = ? AND name = ?', [$it['task_type'], $it['name']])) continue;
        $data = $it['extracted_data'] !== null ? parse_extracted_data($it['extracted_data']) : null;
        if ($it['extracted_data'] !== null && $data === null) throw new RuntimeException("{$it['name']}: data grafik tidak valid");
        $id = uuid();
        $imagePath = null;
        if ($it['image_file']) {
            $imagePath = 'questions/' . $id . '.' . pathinfo($it['image_file'], PATHINFO_EXTENSION);
            save_image($imagePath, file_get_contents("$dir/images/" . basename($it['image_file'])));
        }
        $now = now_utc();
        db_insert('question', [
            'id' => $id,
            'taskType' => $it['task_type'],
            'name' => $it['name'],
            'promptText' => $it['prompt_text'],
            'imagePath' => $imagePath,
            'extractedData' => $data !== null ? json_enc($data) : null,
            'createdById' => $createdById,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);
        $created++;
    }
    return $created;
}
