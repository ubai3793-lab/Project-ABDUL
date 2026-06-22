<?php
/**
 * api/laporan.php
 * GET  /api/laporan.php - Ambil riwayat laporan
 * POST /api/laporan.php - Generate & Download Laporan (CSV)
 */
require_once __DIR__ . '/config.php';
requireRole('admin');

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $riwayat = [];
    $res = $koneksi->query("SELECT id, jenis, filter_kelas, tgl_dari, tgl_sampai, created_at FROM log_ekspor ORDER BY created_at DESC LIMIT 10");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $riwayat[] = $row;
        }
    }

    jsonResponse([
        'success' => true,
        'riwayat' => $riwayat
    ]);
}

if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    
    $jenis      = $body['jenis'] ?? 'rekap-kelas';
    $kelas_id   = $body['kelas_id'] ?? '';
    $tgl_dari   = $body['tgl_dari'] ?? date('Y-m-01');
    $tgl_sampai = $body['tgl_sampai'] ?? date('Y-m-t');

    // 1. Catat ke log_ekspor
    $log = $koneksi->prepare("INSERT INTO log_ekspor (user_id, jenis, filter_kelas, tgl_dari, tgl_sampai, format) VALUES (?, ?, ?, ?, ?, 'csv')");
    $log->bind_param('issss', $_SESSION['user_id'], $jenis, $kelas_id, $tgl_dari, $tgl_sampai);
    $log->execute();
    $log->close();

    // 2. Generate CSV Data
    $csvData = [];
    if ($jenis === 'rekap-kelas' || $jenis === 'detail-siswa') {
        $q = "SELECT a.waktu_scan, u.nama_lengkap, si.nis, k.nama_kelas, mp.nama as mapel, a.status 
              FROM absensi a
              JOIN sesi_absensi sa ON a.sesi_id = sa.id
              JOIN siswa si ON a.siswa_id = si.id
              JOIN users u ON si.user_id = u.id
              JOIN kelas k ON sa.kelas_id = k.id
              JOIN mata_pelajaran mp ON sa.mapel_id = mp.id
              WHERE DATE(sa.tanggal) BETWEEN ? AND ?";
        
        $params = [$tgl_dari, $tgl_sampai];
        $types = "ss";

        if (!empty($kelas_id)) {
            $q .= " AND sa.kelas_id = ?";
            $params[] = $kelas_id;
            $types .= "s";
        }

        $q .= " ORDER BY sa.tanggal ASC, u.nama_lengkap ASC";
        
        $stmt = $koneksi->prepare($q);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();

        // Header CSV
        $csvData[] = ['Waktu', 'NIS', 'Nama Siswa', 'Kelas', 'Mata Pelajaran', 'Status'];

        while ($row = $res->fetch_assoc()) {
            $csvData[] = [
                $row['waktu_scan'], 
                $row['nis'], 
                $row['nama_lengkap'], 
                $row['nama_kelas'], 
                $row['mapel'], 
                strtoupper($row['status'])
            ];
        }
        $stmt->close();
    } else {
        // rekap-mapel
        $csvData[] = ['Report tipe ini belum sepenuhnya diimplementasi'];
    }

    // 3. Generate nama file unik
    $filename = "Laporan_{$jenis}_" . time() . ".csv";

    // Kembalikan CSV content sebagai JSON Base64 atau langsung string
    // Untuk mudahnya kita kirim CSV string dalam JSON
    
    // Output memory
    $f = fopen('php://memory', 'w');
    foreach ($csvData as $line) {
        fputcsv($f, $line, ',');
    }
    fseek($f, 0);
    $csvString = stream_get_contents($f);
    fclose($f);

    jsonResponse([
        'success' => true,
        'message' => 'Laporan berhasil dibuat',
        'filename' => $filename,
        'csv' => base64_encode($csvString)
    ]);
}
