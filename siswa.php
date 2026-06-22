<?php
/**
 * api/siswa.php
 * CRUD Data Siswa (Admin)
 * GET    ?search=&kelas_id=
 * POST   (tambah siswa baru)
 * PUT    ?id=X (edit siswa)
 * DELETE ?id=X (hapus siswa)
 */
require_once __DIR__ . '/config.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    requireRole('admin', 'guru');
} else {
    requireRole('admin');
}

// ─── GET: List semua siswa ─────────────────────────────────
if ($method === 'GET') {
    $search = $_GET['search'] ?? '';
    $kelas_id = $_GET['kelas_id'] ?? '';
    $tingkat = $_GET['tingkat'] ?? '';
    $jurusan = $_GET['jurusan'] ?? '';

    $query = "SELECT s.id, s.nis, s.user_id, u.nama_lengkap, u.email, u.no_hp, 
                     s.jenis_kelamin, s.tgl_lahir, s.alamat, s.no_hp_ortu, s.nama_ortu,
                     k.nama_kelas, k.tingkat, k.jurusan, s.kelas_id, u.aktif, u.foto 
              FROM siswa s 
              JOIN users u ON s.user_id = u.id 
              LEFT JOIN kelas k ON s.kelas_id = k.id 
              WHERE 1=1";
    
    $params = [];
    $types = '';

    if ($search) {
        $query .= " AND (s.nis LIKE ? OR u.nama_lengkap LIKE ?)";
        $searchParam = "%$search%";
        $params[] = $searchParam;
        $params[] = $searchParam;
        $types .= 'ss';
    }

    if ($kelas_id) {
        $query .= " AND s.kelas_id = ?";
        $params[] = $kelas_id;
        $types .= 'i';
    }

    if ($tingkat) {
        $query .= " AND k.tingkat = ?";
        $params[] = $tingkat;
        $types .= 's';
    }

    if ($jurusan) {
        $query .= " AND k.jurusan = ?";
        $params[] = $jurusan;
        $types .= 's';
    }

    $query .= " ORDER BY k.nama_kelas, u.nama_lengkap";

    $stmt = $koneksi->prepare($query);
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

// ─── POST: Tambah atau Edit siswa ────────────────────────
if ($method === 'POST') {
    $is_json = (strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false);
    $body = $is_json ? (json_decode(file_get_contents('php://input'), true) ?? []) : $_POST;

    $id            = $body['id'] ?? ($_GET['id'] ?? null); // Jika ada ID berarti Edit
    $nis           = trim($body['nis'] ?? '');
    $nama_lengkap  = trim($body['nama_lengkap'] ?? '');
    $password      = !empty($body['password']) ? $body['password'] : $nis; // Default password = NIS
    $kelas_id      = !empty($body['kelas_id']) ? $body['kelas_id'] : null;
    $jenis_kelamin = !empty($body['jenis_kelamin']) ? $body['jenis_kelamin'] : null;
    $email         = !empty($body['email']) ? $body['email'] : null;
    $no_hp         = !empty($body['no_hp']) ? $body['no_hp'] : null;
    $tgl_lahir     = !empty($body['tgl_lahir']) ? $body['tgl_lahir'] : null;
    $alamat        = !empty($body['alamat']) ? $body['alamat'] : null;
    $no_hp_ortu    = !empty($body['no_hp_ortu']) ? $body['no_hp_ortu'] : null;
    $nama_ortu     = !empty($body['nama_ortu']) ? $body['nama_ortu'] : null;
    $aktif         = isset($body['aktif']) ? (int)$body['aktif'] : 1;

    if (!$nama_lengkap || (!$id && !$nis)) {
        jsonResponse(['success' => false, 'message' => 'NIS dan Nama Lengkap wajib diisi.'], 400);
    }

    // Upload Foto Handling
    $foto_path = null;
    if (isset($_FILES['foto']) && $_FILES['foto']['error'] === UPLOAD_ERR_OK) {
        $tmp = $_FILES['foto']['tmp_name'];
        $ext = strtolower(pathinfo($_FILES['foto']['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png'];
        if (in_array($ext, $allowed)) {
            $name = time() . '_' . rand(1000,9999) . '.' . $ext;
            $upload_dir = __DIR__ . '/../uploads/';
            if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
            if (move_uploaded_file($tmp, $upload_dir . $name)) {
                $foto_path = 'uploads/' . $name;
            }
        }
    }

    $koneksi->begin_transaction();
    try {
        if ($id) {
            // -- EDIT MODE --
            $g = $koneksi->prepare("SELECT user_id FROM siswa WHERE id = ?");
            $g->bind_param('i', $id);
            $g->execute();
            $row = $g->get_result()->fetch_assoc();
            $g->close();
            if (!$row) throw new Exception('Siswa tidak ditemukan.');
            $user_id = $row['user_id'];

            // Update tabel users
            $query_update = "UPDATE users SET nama_lengkap=?, email=?, no_hp=?, aktif=?";
            $params_update = [$nama_lengkap, $email, $no_hp, $aktif];
            $types_update = "sssi";

            if ($foto_path) {
                $query_update .= ", foto=?";
                $params_update[] = $foto_path;
                $types_update .= "s";
            }
            if (!empty($body['password'])) {
                $query_update .= ", password=?";
                $params_update[] = $body['password'];
                $types_update .= "s";
            }
            $query_update .= " WHERE id=?";
            $params_update[] = $user_id;
            $types_update .= "i";

            $u = $koneksi->prepare($query_update);
            $u->bind_param($types_update, ...$params_update);
            $u->execute();
            $u->close();

            // Update tabel siswa
            $s = $koneksi->prepare("UPDATE siswa SET kelas_id=?, jenis_kelamin=?, tgl_lahir=?, alamat=?, no_hp_ortu=?, nama_ortu=? WHERE id=?");
            $s->bind_param('isssssi', $kelas_id, $jenis_kelamin, $tgl_lahir, $alamat, $no_hp_ortu, $nama_ortu, $id);
            $s->execute();
            $s->close();

            $koneksi->commit();
            jsonResponse(['success' => true, 'message' => 'Data siswa berhasil diperbarui.']);
        } else {
            // -- INSERT MODE --
            // Cek duplikat NIS
            $cek = $koneksi->prepare("SELECT id FROM siswa WHERE nis = ?");
            $cek->bind_param('s', $nis);
            $cek->execute();
            if ($cek->get_result()->num_rows > 0) throw new Exception("NIS '$nis' sudah terdaftar.");
            $cek->close();

            // Cek duplikat username
            $cek2 = $koneksi->prepare("SELECT id FROM users WHERE username = ?");
            $cek2->bind_param('s', $nis);
            $cek2->execute();
            if ($cek2->get_result()->num_rows > 0) throw new Exception("Username '$nis' sudah digunakan.");
            $cek2->close();

            // 1. Insert ke tabel users
            if ($foto_path) {
                $u = $koneksi->prepare("INSERT INTO users (username, password, role, nama_lengkap, email, no_hp, foto) VALUES (?, ?, 'siswa', ?, ?, ?, ?)");
                $u->bind_param('ssssss', $nis, $password, $nama_lengkap, $email, $no_hp, $foto_path);
            } else {
                $u = $koneksi->prepare("INSERT INTO users (username, password, role, nama_lengkap, email, no_hp) VALUES (?, ?, 'siswa', ?, ?, ?)");
                $u->bind_param('sssss', $nis, $password, $nama_lengkap, $email, $no_hp);
            }
            $u->execute();
            $user_id = $u->insert_id;
            $u->close();

            // 2. Insert ke tabel siswa
            $s = $koneksi->prepare("INSERT INTO siswa (user_id, nis, kelas_id, jenis_kelamin, tgl_lahir, alamat, no_hp_ortu, nama_ortu) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $s->bind_param('isisssss', $user_id, $nis, $kelas_id, $jenis_kelamin, $tgl_lahir, $alamat, $no_hp_ortu, $nama_ortu);
            $s->execute();
            $siswa_id = $s->insert_id;
            $s->close();

            $koneksi->commit();
            jsonResponse(['success' => true, 'message' => 'Siswa berhasil ditambahkan.', 'id' => $siswa_id], 201);
        }
    } catch (Exception $e) {
        $koneksi->rollback();
        jsonResponse(['success' => false, 'message' => $e->getMessage()], 400);
    }
}

// ─── DELETE: Hapus siswa ───────────────────────────────────
if ($method === 'DELETE') {
    $id = $_GET['id'] ?? null;
    if (!$id) jsonResponse(['success' => false, 'message' => 'ID siswa diperlukan.'], 400);

    // Ambil user_id dari siswa
    $g = $koneksi->prepare("SELECT user_id FROM siswa WHERE id = ?");
    $g->bind_param('i', $id);
    $g->execute();
    $row = $g->get_result()->fetch_assoc();
    $g->close();

    if (!$row) jsonResponse(['success' => false, 'message' => 'Siswa tidak ditemukan.'], 404);

    // Hapus dari users (cascade akan menghapus siswa juga)
    $d = $koneksi->prepare("DELETE FROM users WHERE id = ?");
    $d->bind_param('i', $row['user_id']);
    
    if ($d->execute()) {
        jsonResponse(['success' => true, 'message' => 'Siswa berhasil dihapus.']);
    } else {
        jsonResponse(['success' => false, 'message' => 'Gagal menghapus siswa.'], 500);
    }
}
