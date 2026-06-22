<?php
/**
 * api/dashboard.php
 * Data dashboard sesuai role (siswa / guru / admin)
 * GET ?role=siswa|guru|admin
 */

require_once __DIR__ . '/config.php';
requireLogin();

$role = $_SESSION['role'];

if ($role === 'siswa') {
    // ── SISWA ────────────────────────────────────────────────
    $siswa_id = null;
    $s = $koneksi->prepare("SELECT id FROM siswa WHERE user_id = ?");
    $s->bind_param('i', $_SESSION['user_id']);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();

    if (!$row) jsonResponse(['success' => false, 'message' => 'Data siswa tidak ditemukan.'], 404);
    $siswa_id = $row['id'];

    // Statistik
    $stat = $koneksi->prepare(
        "SELECT
           SUM(a.status = 'hadir') AS hadir,
           SUM(a.status = 'izin' OR a.status = 'sakit') AS izin_sakit,
           SUM(a.status = 'alpa') AS alpa
         FROM absensi a WHERE a.siswa_id = ?"
    );
    $stat->bind_param('i', $siswa_id);
    $stat->execute();
    $stats = $stat->get_result()->fetch_assoc();
    $stat->close();

    // Riwayat 10 absensi terbaru
    $riwayat = [];
    $r = $koneksi->prepare(
        "SELECT sa.tanggal, mp.nama AS mata_pelajaran, a.waktu_scan, a.status
         FROM absensi a
         JOIN sesi_absensi sa  ON a.sesi_id  = sa.id
         JOIN mata_pelajaran mp ON sa.mapel_id = mp.id
         WHERE a.siswa_id = ?
         ORDER BY sa.tanggal DESC, a.waktu_scan DESC
         LIMIT 10"
    );
    $r->bind_param('i', $siswa_id);
    $r->execute();
    $res = $r->get_result();
    while ($row = $res->fetch_assoc()) $riwayat[] = $row;
    $r->close();

    jsonResponse([
        'success' => true,
        'nama'    => $_SESSION['nama_lengkap'],
        'stats'   => $stats,
        'riwayat' => $riwayat,
    ]);

} elseif ($role === 'guru') {
    // ── GURU ─────────────────────────────────────────────────
    $guru_id = $_SESSION['guru_id'] ?? null;
    if (!$guru_id) {
        $g = $koneksi->prepare("SELECT id FROM guru WHERE user_id=?");
        $g->bind_param('i', $_SESSION['user_id']);
        $g->execute();
        $guru_id = $g->get_result()->fetch_assoc()['id'] ?? null;
        $g->close();
        $_SESSION['guru_id'] = $guru_id;
    }

    // Jadwal hari ini
    $hari_ini = date('l'); // English day name
    $hari_map = ['Monday'=>'Senin','Tuesday'=>'Selasa','Wednesday'=>'Rabu','Thursday'=>'Kamis','Friday'=>'Jumat','Saturday'=>'Sabtu'];
    $hari_id  = $hari_map[$hari_ini] ?? 'Senin';

    $jadwal = [];
    $j = $koneksi->prepare(
        "SELECT jp.id, k.id AS kelas_id, k.nama_kelas, mp.id AS mapel_id, mp.nama AS mata_pelajaran, jp.jam_mulai, jp.jam_selesai
         FROM jadwal_pelajaran jp
         JOIN kelas k ON jp.kelas_id = k.id
         JOIN mata_pelajaran mp ON jp.mapel_id = mp.id
         WHERE jp.guru_id = ? AND jp.hari = ?"
    );
    $j->bind_param('is', $guru_id, $hari_id);
    $j->execute();
    $jres = $j->get_result();
    while ($row = $jres->fetch_assoc()) $jadwal[] = $row;
    $j->close();

    // Riwayat sesi absensi
    $sesi = [];
    $rs = $koneksi->prepare(
        "SELECT sa.id, k.nama_kelas, mp.nama AS mata_pelajaran,
                sa.tanggal, sa.jam_mulai, sa.jam_selesai, sa.status,
                sa.total_hadir, sa.total_siswa
         FROM sesi_absensi sa
         JOIN kelas k ON sa.kelas_id = k.id
         JOIN mata_pelajaran mp ON sa.mapel_id = mp.id
         WHERE sa.guru_id = ?
         ORDER BY sa.tanggal DESC, sa.jam_mulai DESC
         LIMIT 10"
    );
    $rs->bind_param('i', $guru_id);
    $rs->execute();
    $rres = $rs->get_result();
    while ($row = $rres->fetch_assoc()) $sesi[] = $row;
    $rs->close();

    jsonResponse([
        'success' => true,
        'nama'    => $_SESSION['nama_lengkap'],
        'jadwal'  => $jadwal,
        'sesi'    => $sesi,
    ]);

} elseif ($role === 'admin') {
    // ── ADMIN ────────────────────────────────────────────────

    // Total siswa aktif
    $total_siswa = $koneksi->query("SELECT COUNT(*) AS total FROM users WHERE role='siswa' AND aktif=1")->fetch_assoc()['total'];

    // Alpa hari ini
    $alpa_hari = $koneksi->prepare(
        "SELECT COUNT(*) AS total FROM absensi a
         JOIN sesi_absensi sa ON a.sesi_id = sa.id
         WHERE sa.tanggal = CURDATE() AND a.status = 'alpa'"
    );
    $alpa_hari->execute();
    $alpa = $alpa_hari->get_result()->fetch_assoc()['total'];
    $alpa_hari->close();

    // Tingkat kehadiran bulan ini (%)
    $persen = $koneksi->query(
        "SELECT ROUND(SUM(a.status='hadir')/COUNT(*)*100,1) AS persen
         FROM absensi a
         JOIN sesi_absensi sa ON a.sesi_id=sa.id
         WHERE MONTH(sa.tanggal)=MONTH(CURDATE()) AND YEAR(sa.tanggal)=YEAR(CURDATE())"
    )->fetch_assoc()['persen'] ?? 0;

    // Chart: kehadiran 5 hari terakhir
    $chart = [];
    $c = $koneksi->query(
        "SELECT sa.tanggal,
                ROUND(SUM(a.status='hadir')/COUNT(*)*100,1) AS persen
         FROM absensi a
         JOIN sesi_absensi sa ON a.sesi_id=sa.id
         WHERE sa.tanggal >= DATE_SUB(CURDATE(), INTERVAL 5 DAY)
         GROUP BY sa.tanggal
         ORDER BY sa.tanggal ASC"
    );
    while ($row = $c->fetch_assoc()) $chart[] = $row;

    // Kelas sedang aktif
    $kelas_aktif = [];
    $ka = $koneksi->query(
        "SELECT sa.id, k.nama_kelas, mp.nama AS mata_pelajaran, sa.status, sa.total_hadir, sa.total_siswa
         FROM sesi_absensi sa
         JOIN kelas k ON sa.kelas_id=k.id
         JOIN mata_pelajaran mp ON sa.mapel_id=mp.id
         WHERE sa.tanggal=CURDATE()
         ORDER BY sa.jam_mulai DESC
         LIMIT 5"
    );
    while ($row = $ka->fetch_assoc()) $kelas_aktif[] = $row;

    // Statistik per kelas
    $per_kelas = [];
    $pk = $koneksi->query(
        "SELECT 
            k.nama_kelas,
            COUNT(DISTINCT s.id) AS total_siswa,
            COUNT(DISTINCT CASE WHEN a.status='hadir' AND sa.tanggal=CURDATE() THEN a.id END) AS hadir_hari_ini,
            COUNT(DISTINCT CASE WHEN a.status='alpa' AND sa.tanggal=CURDATE() THEN a.id END) AS alpa_hari_ini,
            ROUND(
                SUM(CASE WHEN a.status='hadir' AND MONTH(sa.tanggal)=MONTH(CURDATE()) AND YEAR(sa.tanggal)=YEAR(CURDATE()) THEN 1 ELSE 0 END)
                / NULLIF(COUNT(CASE WHEN MONTH(sa.tanggal)=MONTH(CURDATE()) AND YEAR(sa.tanggal)=YEAR(CURDATE()) THEN a.id END), 0) * 100
            , 1) AS persen_bulan_ini
         FROM kelas k
         LEFT JOIN siswa s ON s.kelas_id = k.id
         LEFT JOIN absensi a ON a.siswa_id = s.id
         LEFT JOIN sesi_absensi sa ON a.sesi_id = sa.id
         WHERE s.id IS NOT NULL
         GROUP BY k.id, k.nama_kelas
         ORDER BY k.nama_kelas"
    );
    if ($pk) while ($row = $pk->fetch_assoc()) $per_kelas[] = $row;

    jsonResponse([
        'success'      => true,
        'nama'         => $_SESSION['nama_lengkap'],
        'total_siswa'  => $total_siswa,
        'alpa_hari'    => $alpa,
        'persen_hadir' => $persen,
        'chart'        => $chart,
        'kelas_aktif'  => $kelas_aktif,
        'per_kelas'    => $per_kelas,
    ]);
} else {
    jsonResponse(['success' => false, 'message' => 'Role tidak dikenal.'], 400);
}
