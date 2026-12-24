<?php
error_reporting(E_ALL & ~E_STRICT & ~E_DEPRECATED);
ini_set('display_errors', 0); // Bebas dari error display PHP agar JSON Next.js tidak rusak
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    exit(0);
}

// 1. Koneksi MySQL Lokal INLIS Lite
$conn = @new mysqli('127.0.0.1', 'root', '', 'inlislite_batang', '3309');

if ($conn->connect_error) {
    echo json_encode(["error" => "Koneksi database lokal gagal: " . $conn->connect_error]);
    exit();
}

function getVal($body, $key, $default = null) {
    return isset($body[$key]) && $body[$key] !== '' ? $body[$key] : $default;
}

if (isset($_GET['action']) && $_GET['action'] == 'insert-member') {
    $raw = file_get_contents('php://input');
    file_put_contents('debug_log.json', $raw); // Backup log data masuk
    
    $body = json_decode($raw, true);
    if (!$body) {
        echo json_encode(["error" => "Format JSON dari Next.js tidak valid"]);
        exit();
    }

    // 2. Generate MemberNo Otomatis (Format: 01 + YYYYMM + 3 digit sequence)
    $prefix = "01" . date('Ym');
    $res = $conn->query("SELECT MAX(CAST(SUBSTRING(MemberNo, 9, 3) AS UNSIGNED)) as last_seq FROM members WHERE MemberNo LIKE '" . $prefix . "%'");
    $row = $res->fetch_assoc();
    $last_seq = isset($row['last_seq']) ? intval($row['last_seq']) : 0;
    $memberNo = $prefix . str_pad($last_seq + 1, 3, "0", STR_PAD_LEFT);

    // 3. Simpan Pas Foto Anggota
    $finalPhoto = null;
    $urlFoto = getVal($body, 'photo_url', getVal($body, 'photoUrl'));
    if ($urlFoto) {
        $targetFolder = 'C:/xampp/htdocs/inlislite3/uploaded_files/foto_anggota/';
        if (!file_exists($targetFolder)) { 
            mkdir($targetFolder, 0777, true); 
        }
        $finalPhoto = 'foto_' . $memberNo . '.jpeg';
        
        $arrContextOptions = array(
            "ssl" => array(
                "verify_peer" => false,
                "verify_peer_name" => false,
            ),
        );
        $imageData = @file_get_contents($urlFoto, false, stream_context_create($arrContextOptions));
        if ($imageData) { 
            file_put_contents($targetFolder . $finalPhoto, $imageData); 
        }
    }

    // 4. Konversi Status Perkawinan
    $maritalMap = array('Belum Menikah' => 1, 'Menikah' => 2, 'Cerai' => 3);
    $maritalRaw = getVal($body, 'marital_status_id', getVal($body, 'maritalStatusId', 1));
    $maritalId = is_numeric($maritalRaw) ? intval($maritalRaw) : (isset($maritalMap[$maritalRaw]) ? $maritalMap[$maritalRaw] : 1);

    // 5. Perhitungan EndDate Dinamis dari Tabel jenis_anggota
    $jenisRaw = getVal($body, 'jenis_anggota_id', getVal($body, 'jenisAnggotaId', 13));
    $jenisMap = array('Umum' => 2, 'Mahasiswa' => 12, 'Pelajar' => 13, 'Istimewa' => 14, 'PNS/TNI/POLRI' => 15);
    $jenisId = is_numeric($jenisRaw) ? intval($jenisRaw) : (isset($jenisMap[$jenisRaw]) ? $jenisMap[$jenisRaw] : 13);

    $masaBerlaku = 1095; // Default 3 tahun
    $stmtJenis = $conn->prepare("SELECT MasaBerlakuAnggota FROM jenis_anggota WHERE id = ?");
    if ($stmtJenis) {
        $stmtJenis->bind_param("i", $jenisId);
        $stmtJenis->execute();
        $resJenis = $stmtJenis->get_result();
        if ($rowJenis = $resJenis->fetch_assoc()) {
            $valMasa = intval($rowJenis['MasaBerlakuAnggota']);
            if ($valMasa > 0) $masaBerlaku = $valMasa;
        }
        $stmtJenis->close();
    }

    $registerDate = date('Y-m-d H:i:s');
    $endDateObj = new DateTime($registerDate);
    $endDateObj->modify("+$masaBerlaku days");
    $endDate = $endDateObj->format('Y-m-d H:i:s');
    $endDateOnly = $endDateObj->format('Y-m-d');

    // Format Tanggal Lahir
    $dob = getVal($body, 'date_of_birth', getVal($body, 'dateOfBirth'));
    if ($dob) {
        $dob = date('Y-m-d', strtotime($dob));
    } else {
        $dob = null;
    }

    // 6. Mapping Pekerjaan: Cek dua format properti (job_id / jobId)
    $jobMapFromNext = array(
        1 => 1,  // Next.js (1: PNS)             -> INLIS (1: Pegawai Negeri)
        2 => 3,  // Next.js (2: TNI/Polri)        -> INLIS (3: TNI/POLRI)
        3 => 4,  // Next.js (3: Swasta)           -> INLIS (4: Pegawai Swasta)
        4 => 7,  // Next.js (4: Wirausaha)        -> INLIS (7: Wiraswasta)
        5 => 9,  // Next.js (5: Pelajar)          -> INLIS (9: Pelajar)
        6 => 10, // Next.js (6: Mahasiswa)        -> INLIS (10: Mahasiswa)
        7 => 11, // Next.js (7: Ibu Rumah Tangga) -> INLIS (11: Lainnya)
        8 => 11  // Next.js (8: Lainnya)          -> INLIS (11: Lainnya)
    );

    $rawJobId = getVal($body, 'job_id', getVal($body, 'jobId', 8)); // Toleran terhadap snake_case & camelCase
    $rawJobId = intval($rawJobId);
    $jobId = isset($jobMapFromNext[$rawJobId]) ? $jobMapFromNext[$rawJobId] : 11;

    // Nama Instansi / Sekolah (Toleran terhadap institution_name & institutionName)
    $institutionName = getVal($body, 'institution_name', getVal($body, 'institutionName'));

    // 7. Query SQL INSERT INTO members (39 Kolom Sesuai Skema INLIS)
    $sql = "INSERT INTO members (
        MemberNo, Fullname, PlaceOfBirth, DateOfBirth, Address, AddressNow,
        City, Province, CityNow, ProvinceNow, Kecamatan, Kelurahan, RT, RW, 
        KecamatanNow, KelurahanNow, RTNow, RWNow, IdentityType_id, IdentityNo, 
        EducationLevel_id, Sex_id, MaritalStatus_id, Agama_id, Email, NoHp, 
        PhotoUrl, RegisterDate, EndDate, CreateDate, CreateBy, JenisAnggota_id, StatusAnggota_id,
        Job_id, InstitutionName, MotherMaidenName, NamaDarurat, TelpDarurat, StatusHubunganDarurat, Phone
    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"; // 40 kolom

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        echo json_encode(["error" => "Gagal menyiapkan SQL statement: " . $conn->error]);
        exit();
    }

    // 8. Pemetaan Parameter Array Pas Selaras dengan SQL
    $params = [
        $memberNo, 
        getVal($body, 'fullname', getVal($body, 'fullName')),
        getVal($body, 'place_of_birth', getVal($body, 'placeOfBirth')), 
        $dob,
        getVal($body, 'address'), 
        getVal($body, 'address'),
        getVal($body, 'city', 'Batang'),
        getVal($body, 'province', 'Jawa Tengah'),
        getVal($body, 'city', 'Batang'),
        getVal($body, 'province', 'Jawa Tengah'),
        getVal($body, 'kecamatan'), 
        getVal($body, 'kelurahan'), 
        getVal($body, 'rt'), 
        getVal($body, 'rw'),
        getVal($body, 'kecamatan'), 
        getVal($body, 'kelurahan'), 
        getVal($body, 'rt'),        
        getVal($body, 'rw'),        
        intval(getVal($body, 'identity_type_id', getVal($body, 'identityTypeId', 1))), 
        getVal($body, 'identity_no', getVal($body, 'identityNo')),
        intval(getVal($body, 'education_level_id', getVal($body, 'educationLevelId', 1))), 
        intval(getVal($body, 'sex_id', getVal($body, 'sexId', 1))), 
        $maritalId, 
        intval(getVal($body, 'agama_id', getVal($body, 'agamaId', 1))),
        getVal($body, 'email'), 
        getVal($body, 'no_hp', getVal($body, 'phone')), 
        $finalPhoto, 
        $registerDate, 
        $endDate,      
        date('Y-m-d H:i:s'), 
        58,               // CreateBy (Petugas Admin)
        $jenisId, 
        3,                // StatusAnggota_id (Aktif)
        $jobId,           // Job_id (Telah terkonversi ke ID 10 untuk Mahasiswa)
        $institutionName, // InstitutionName (Nama Kampus/Sekolah)
        getVal($body, 'mother_maiden_name', getVal($body, 'motherMaidenName')), 
        getVal($body, 'nama_darurat', getVal($body, 'namaDarurat')), 
        getVal($body, 'telp_darurat', getVal($body, 'telpDarurat')), 
        getVal($body, 'status_hubungan_darurat', getVal($body, 'statusHubunganDarurat')),
        getVal($body, 'phone')     // FIX: telepon rumah → kolom Phone di INLIS
    ];

    // Binding parameter dinamis
    $types = str_repeat('s', count($params));
    $stmt->bind_param($types, ...$params);

    if ($stmt->execute()) {
        echo json_encode([
            "success"   => true,
            "member_no" => $memberNo,
            "end_date"  => $endDateOnly
        ]);
    } else {
        echo json_encode(["error" => "Database MySQL Error: " . $stmt->error]);
    }

    $stmt->close();
    $conn->close();
} else {
    echo json_encode(["status" => "online", "message" => "Jembatan data INLIS Lite siap menerima instruksi."]);
}
?>