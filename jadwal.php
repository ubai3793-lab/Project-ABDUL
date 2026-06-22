<?php
/**
 * api/jadwal.php
 * CRUD Data Jadwal Pelajaran (Admin)
 * GET    ?kelas_id=&hari=
 * POST   (tambah jadwal)
 * PUT    ?id=X (edit jadwal)
 * DELETE ?id=X (hapus jadwal)
 */
require_once __DIR__ . '/config.php';
requireRole('admin');

$method = $_SERVER['REQUEST_METHOD'];

// ─── GET: List jadwal ─────────────────────────────────────
if ($method === 'GET') {
    $kelas_id = $_GET['kelas_id'] ?? '';
    $hari = $_GET['hari'] ?? '';

    $query = "SELECT jp.id, jp.hari, jp.jam_mulai, jp.jam_selesai, 
                     k.id AS kelas_id, k.nama_kelas, 
                     g.id AS guru_id, u.nama_lengkap AS nama_guru, 
                     mp.id AS mapel_id, mp.nama AS nama_mapel
              FROM jadwal_pelajaran jp
              JOIN kelas k ON jp.kelas_id = k.id
              JOIN guru g ON jp.guru_id = g.id
              JOIN users u ON g.user_id = u.id
              JOIN mata_pelajaran mp ON jp.mapel_id = mp.id
              WHERE 1=1";
    
    $params = [];
    $types = '';

    if ($kelas_id) {
        $query .= " AND jp.kelas_id = ?";
        $params[] = $kelas_id;
        $types .= 'i';
    }

    if ($hari) {
        $query .= " AND jp.hari = ?";
        $params[] = $hari;
        $types .= 's';
    }

    $query .= " ORDER BY FIELD(jp.hari, 'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu','Minggu'), jp.jam_mulai ASC, k.nama_kelas ASC";

    $stmt = $koneksi->prepare($query);
    if (!$stmt) {
        jsonResponse(['success' => false, 'message' => 'Prepare failed: ' . $koneksi->error]);
    }
    if ($types) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    
    $data = [];
    while ($row = $res->fetch_assoc()) {
        $data[] = $row;
    }
    $stmt->close();

    jsonResponse(['success' => true, 'data' => $data]);
}

// ─── POST: Tambah jadwal baru ───────────────────────────────
if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);

    $kelas_id = $body['kelas_id'] ?? null;
    $guru_id = $body['guru_id'] ?? null;
    $mapel_id = $body['mapel_id'] ?? null;
    $hari = $body['hari'] ?? null;
    $jam_mulai = $body['jam_mulai'] ?? null;
    $jam_selesai = $body['jam_selesai'] ?? null;
    
    // Default tahun_ajaran_id ke 1 untuk sementara (bisa dikembangkan)
    $tahun_ajaran_id = 1;

    if (!$kelas_id || !$guru_id || !$mapel_id || !$hari || !$jam_mulai || !$jam_selesai) {
        jsonResponse(['success' => false, 'message' => 'Semua field wajib diisi.'], 400);
    }

    // Cek bentrok jam guru di hari yang sama
    $cek = $koneksi->prepare("SELECT id FROM jadwal_pelajaran WHERE guru_id = ? AND hari = ? AND ((jam_mulai <= ? AND jam_selesai > ?) OR (jam_mulai < ? AND jam_selesai >= ?))");
    $cek->bind_param('isssss', $guru_id, $hari, $jam_mulai, $jam_mulai, $jam_selesai, $jam_selesai);
    $cek->execute();
    if ($cek->get_result()->num_rows > 0) {
        $cek->close();
        jsonResponse(['success' => false, 'message' => 'Guru tersebut sudah memiliki jadwal lain pada jam tersebut di hari yang sama.'], 409);
    }
    $cek->close();

    // Cek bentrok jadwal kelas di hari dan jam yang sama
    $cekKelas = $koneksi->prepare("SELECT id FROM jadwal_pelajaran WHERE kelas_id = ? AND hari = ? AND ((jam_mulai <= ? AND jam_selesai > ?) OR (jam_mulai < ? AND jam_selesai >= ?))");
    $cekKelas->bind_param('isssss', $kelas_id, $hari, $jam_mulai, $jam_mulai, $jam_selesai, $jam_selesai);
    $cekKelas->execute();
    if ($cekKelas->get_result()->num_rows > 0) {
        $cekKelas->close();
        jsonResponse(['success' => false, 'message' => 'Kelas tersebut sudah memiliki pelajaran lain pada jam tersebut.'], 409);
    }
    $cekKelas->close();

    $ins = $koneksi->prepare("INSERT INTO jadwal_pelajaran (kelas_id, guru_id, mapel_id, tahun_ajaran_id, hari, jam_mulai, jam_selesai) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $ins->bind_param('iiiisss', $kelas_id, $guru_id, $mapel_id, $tahun_ajaran_id, $hari, $jam_mulai, $jam_selesai);
    
    if ($ins->execute()) {
        jsonResponse(['success' => true, 'message' => 'Jadwal berhasil ditambahkan.', 'id' => $ins->insert_id], 201);
    } else {
        jsonResponse(['success' => false, 'message' => 'Gagal menambahkan jadwal: ' . $koneksi->error], 500);
    }
}

// ─── PUT: Edit jadwal ───────────────────────────────────────
if ($method === 'PUT') {
    $id = $_GET['id'] ?? null;
    if (!$id) jsonResponse(['success' => false, 'message' => 'ID jadwal diperlukan.'], 400);

    $body = json_decode(file_get_contents('php://input'), true);

    $kelas_id = $body['kelas_id'] ?? null;
    $guru_id = $body['guru_id'] ?? null;
    $mapel_id = $body['mapel_id'] ?? null;
    $hari = $body['hari'] ?? null;
    $jam_mulai = $body['jam_mulai'] ?? null;
    $jam_selesai = $body['jam_selesai'] ?? null;

    if (!$kelas_id || !$guru_id || !$mapel_id || !$hari || !$jam_mulai || !$jam_selesai) {
        jsonResponse(['success' => false, 'message' => 'Semua field wajib diisi.'], 400);
    }

    $upd = $koneksi->prepare("UPDATE jadwal_pelajaran SET kelas_id=?, guru_id=?, mapel_id=?, hari=?, jam_mulai=?, jam_selesai=? WHERE id=?");
    $upd->bind_param('iiisssi', $kelas_id, $guru_id, $mapel_id, $hari, $jam_mulai, $jam_selesai, $id);
    
    if ($upd->execute()) {
        jsonResponse(['success' => true, 'message' => 'Jadwal berhasil diperbarui.']);
    } else {
        jsonResponse(['success' => false, 'message' => 'Gagal memperbarui jadwal: ' . $koneksi->error], 500);
    }
}

// ─── DELETE: Hapus jadwal ───────────────────────────────────
if ($method === 'DELETE') {
    $id = $_GET['id'] ?? null;
    if (!$id) jsonResponse(['success' => false, 'message' => 'ID jadwal diperlukan.'], 400);

    $del = $koneksi->prepare("DELETE FROM jadwal_pelajaran WHERE id = ?");
    $del->bind_param('i', $id);
    
    if ($del->execute()) {
        jsonResponse(['success' => true, 'message' => 'Jadwal berhasil dihapus.']);
    } else {
        jsonResponse(['success' => false, 'message' => 'Gagal menghapus jadwal.'], 500);
    }
}
