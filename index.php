<?php
// 1. Include config di awal (mutlak diperlukan)
include 'config.php';

// 2. Cek jika sudah login, langsung lempar ke dashboard
if (isset($_SESSION['username'])) {
    header("Location: " . $base_url . "dashboard.php");
    exit();
}

$error = "";

// 3. Proses Login
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Gunakan variabel $koneksi dari config.php
    $username = mysqli_real_escape_string($koneksi, $_POST['username']);
    $password = $_POST['password']; // Jangan escape, password_verify butuh nilai aslinya

    // Query hanya berdasarkan username
    $query = "SELECT * FROM users WHERE username='$username' LIMIT 1";
    $result = mysqli_query($koneksi, $query);

    if (mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_assoc($result);

        // 1. Cek apakah akun terblokir
        if (isset($data['status']) && $data['status'] == 0) {
            header('Location: ' . $base_url . 'index.php?msg=account_blocked');
            exit;
        }

        // 2. Verifikasi Password
        if (password_verify($password, $data['password'])) {
            // LOGIN BERHASIL -> Reset percobaan gagal
            mysqli_query($koneksi, "UPDATE users SET failed_attempts = 0 WHERE id = '{$data['id']}'");
            
            // --- NEW: PERSISTENT PASSWORD SECURITY FLAG ---
            $is_secure_now = ($data['level'] == 7 || validate_password($password) === true) ? 1 : 0;
            if ($is_secure_now != $data['is_secure'] && $data['level'] != 7) {
                mysqli_query($koneksi, "UPDATE users SET is_secure = '$is_secure_now' WHERE id = '{$data['id']}'");
            }

            // --- NEW: PASSWORD EXPIRY CHECK ---
            $pw_age_days = (time() - strtotime($data['password_changed_at'])) / (86400);
            if ($pw_age_days >= PASSWORD_EXPIRY_DAYS && $data['level'] != 7) {
                $_SESSION['password_expired'] = true;
            }

            // --- MFA INTERCEPTION ---
            if (isset($data['mfa_enabled']) && $data['mfa_enabled'] == 1 && $data['level'] != 7) {
                $_SESSION['pending_user_id'] = $data['id'];
                $_SESSION['is_secure'] = $is_secure_now;
                
                if (empty($data['telegram_chat_id'])) {
                    header("Location: setup_mfa.php");
                    exit();
                } else {
                    $otp = generateOTP();
                    $expiry = date('Y-m-d H:i:s', strtotime('+5 minutes'));
                    mysqli_query($koneksi, "UPDATE users SET otp_code = '$otp', otp_expiry = '$expiry' WHERE id = '".$data['id']."'");
                    sendMFA_Telegram($koneksi, $data['id'], $otp);
                    header("Location: verify_mfa.php");
                    exit();
                }
            }

            // Normal Login (Jika MFA Off)
            $_SESSION['user_id'] = $data['id'];
            $_SESSION['username'] = $data['username'];
            $_SESSION['nama_lengkap'] = $data['nama_lengkap'];
            $_SESSION['level'] = $data['level'];
            $_SESSION['unit_kerja'] = $data['unit_kerja'];
            $_SESSION['latitude'] = $data['latitude'];
            $_SESSION['longitude'] = $data['longitude'];
            $_SESSION['is_secure'] = $is_secure_now;

            // --- ONE DEVICE ONE BROWSER ENFORCEMENT ---
            $new_session_id = session_id();
            mysqli_query($koneksi, "UPDATE users SET last_session_id = '$new_session_id' WHERE id = '".$data['id']."'");

            // --- Telegram Alert for admin_pusat ---
            notifyAdminLogin($koneksi, $data['username'], $data['id'], $data['nama_lengkap']);

            // Catat ke Audit Trail
            catat_log($koneksi, $data['id'], 'LOGIN', 'Sistem', 0, 'User berhasil login ke aplikasi');

            // Redirection based on Level
            if ($data['level'] == 6) {
                header("Location: dashboard.php");
            } elseif ($data['level'] == 7) {
                header("Location: input_tamu.php");
            } else {
                header("Location: dashboard.php");
            }
            exit();
        } else {
            // LOGIN GAGAL -> Tambahkan percobaan gagal
            $new_fails = $data['failed_attempts'] + 1;
            $uid = $data['id'];
            
            if ($new_fails >= 3) {
                // BLOKIR AKUN
                mysqli_query($koneksi, "UPDATE users SET failed_attempts = $new_fails, status = 0 WHERE id = '$uid'");
                header('Location: ' . $base_url . 'index.php?msg=account_blocked');
            } else {
                // Update jumlah gagal
                mysqli_query($koneksi, "UPDATE users SET failed_attempts = $new_fails WHERE id = '$uid'");
                $left = 3 - $new_fails;
                header('Location: ' . $base_url . 'index.php?msg=wrong_password&left=' . $left);
            }
            exit();
        }
    } else {
        $error = "Username atau Password salah!";
    }
}
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | HSSE Management System</title>
    <link rel="icon" href="img/logo-pln.png" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <style>
        :root {
            --primary: #0ea5e9;
            --secondary: #0284c7;
            --accent: #f59e0b;
            --glass: rgba(255, 255, 255, 0.9);
            --bg: linear-gradient(135deg, #075985 0%, #0c4a6e 100%);
        }

        body {
            margin: 0;
            padding: 0;
            font-family: 'Inter', sans-serif;
            background: linear-gradient(rgba(12, 74, 110, 0.7), rgba(12, 74, 110, 0.8)), url('img/bg-hsse.png');
            background-size: cover;
            background-position: center;
            height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            color: #1e293b;
        }

        body::before {
            content: "";
            position: absolute;
            width: 300px;
            height: 300px;
            background: var(--primary);
            filter: blur(100px);
            border-radius: 50%;
            top: 10%;
            left: 15%;
            opacity: 0.3;
            z-index: 0;
        }

        body::after {
            content: "";
            position: absolute;
            width: 400px;
            height: 400px;
            background: var(--accent);
            filter: blur(120px);
            border-radius: 50%;
            bottom: 10%;
            right: 15%;
            opacity: 0.2;
            z-index: 0;
        }

        .login-container {
            width: 100%;
            max-width: 420px;
            padding: 40px;
            background: var(--glass);
            backdrop-filter: blur(15px);
            -webkit-backdrop-filter: blur(15px);
            border-radius: 24px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.4);
            border: 1px solid rgba(255, 255, 255, 0.4);
            animation: slideUp 0.7s cubic-bezier(0.16, 1, 0.3, 1);
            position: relative;
            z-index: 10;
            margin: 20px;
            box-sizing: border-box;
        }

        @keyframes slideUp {
            from { opacity: 0; transform: translateY(30px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .header-area {
            text-align: center;
            margin-bottom: 35px;
        }

        .header-logo {
            width: 90px;
            margin-bottom: 20px;
            filter: drop-shadow(0 4px 6px rgba(0,0,0,0.1));
        }

        h2 { 
            font-weight: 800; 
            font-size: 24px;
            color: #0c4a6e; 
            margin: 0 0 5px 0; 
        }
        
        .subtitle { 
            color: #64748b; 
            font-size: 14px; 
            font-weight: 500;
        }

        .form-group { 
            margin-bottom: 20px; 
        }

        label { 
            display: block; 
            font-size: 13px; 
            font-weight: 700; 
            color: #334155; 
            margin-bottom: 10px; 
            margin-left: 4px;
        }
        
        .input-wrapper { 
            position: relative; 
        }

        .input-wrapper i { 
            position: absolute; 
            left: 18px; 
            top: 50%; 
            transform: translateY(-50%); 
            color: #94a3b8; 
            font-size: 16px;
            transition: all 0.3s; 
        }
        
        input {
            width: 100%;
            padding: 15px 16px 15px 52px;
            background: rgba(248, 250, 252, 0.8);
            border: 2px solid #e2e8f0;
            border-radius: 16px;
            font-size: 15px;
            font-family: inherit;
            color: #1e293b;
            transition: all 0.3s ease;
            box-sizing: border-box;
        }

        input::placeholder {
            color: #94a3b8;
        }

        input:focus {
            border-color: var(--primary);
            background: #fff;
            outline: none;
            box-shadow: 0 0 0 5px rgba(14, 165, 233, 0.15);
        }
        
        input:focus + i { 
            color: var(--primary); 
            transform: translateY(-50%) scale(1.1);
        }

        .input-wrapper .toggle-password {
            position: absolute;
            right: 18px;
            left: auto;
            top: 50%;
            transform: translateY(-50%);
            cursor: pointer;
            color: #94a3b8;
            transition: all 0.3s;
            z-index: 5;
            padding: 5px;
        }

        .input-wrapper .toggle-password:hover {
            color: var(--primary);
        }

        .btn-login {
            width: 100%;
            padding: 16px;
            background: var(--primary);
            background: linear-gradient(135deg, var(--primary) 0%, #0284c7 100%);
            color: white;
            border: none;
            border-radius: 16px;
            font-weight: 800;
            font-size: 16px;
            cursor: pointer;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            margin-top: 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            box-shadow: 0 10px 15px -3px rgba(14, 165, 233, 0.3);
        }

        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 20px 25px -5px rgba(14, 165, 233, 0.4);
            filter: brightness(1.1);
        }

        .btn-login:active {
            transform: translateY(0);
        }

        .btn-wa {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 8px 20px;
            margin-top: 15px;
            background: #25d366;
            color: white;
            text-decoration: none;
            border-radius: 50px;
            font-weight: 700;
            font-size: 12px;
            transition: all 0.3s ease;
            box-shadow: 0 4px 10px rgba(37, 211, 102, 0.2);
            align-self: center;
        }

        .btn-wa:hover {
            background: #128c7e;
            transform: translateY(-1px);
            box-shadow: 0 6px 12px rgba(37, 211, 102, 0.3);
            color: white;
        }

        .btn-apk {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 8px 20px;
            margin-top: 15px;
            background: #3b82f6;
            color: white;
            text-decoration: none;
            border-radius: 50px;
            font-weight: 700;
            font-size: 12px;
            transition: all 0.3s ease;
            box-shadow: 0 4px 10px rgba(59, 130, 246, 0.2);
            align-self: center;
        }

        .btn-apk:hover {
            background: #2563eb;
            transform: translateY(-1px);
            box-shadow: 0 6px 12px rgba(59, 130, 246, 0.3);
            color: white;
        }

        .error-alert {
            background: #fff1f2;
            border: 1px solid #ffe4e6;
            color: #e11d48;
            padding: 14px;
            border-radius: 16px;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 25px;
            display: flex;
            align-items: center;
            gap: 12px;
            animation: shake 0.6s cubic-bezier(.36,.07,.19,.97) both;
        }

        @keyframes shake {
            10%, 90% { transform: translate3d(-1px, 0, 0); }
            20%, 80% { transform: translate3d(2px, 0, 0); }
            30%, 50%, 70% { transform: translate3d(-4px, 0, 0); }
            40%, 60% { transform: translate3d(4px, 0, 0); }
        }

        .footer-note {
            text-align: center;
            margin-top: 25px;
            font-size: 12px;
            color: #94a3b8;
            font-weight: 500;
        }

        @media (max-width: 480px) {
            .login-container {
                padding: 30px 20px;
            }
        }
    </style>
</head>

<body>
    <div class="login-container">
        <div class="header-area">
            <img src="img/logo-hsse.png" alt="HSSE Logo" class="header-logo">
            <h2>HSSE Management System</h2>
        </div>

        <?php if ($error != ""): ?>
            <div class="error-alert">
                <i class="fas fa-circle-exclamation" style="font-size: 18px;"></i>
                <div><?= $error ?></div>
            </div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Username</label>
                <div class="input-wrapper">
                    <input type="text" name="username" required placeholder="Ketik username Anda..." autocomplete="off" autofocus>
                    <i class="fas fa-user-shield"></i>
                </div>
            </div>

            <div class="form-group">
                <label>Password</label>
                <div class="input-wrapper">
                    <input type="password" name="password" id="password" required placeholder="Ketik password Anda...">
                    <i class="fas fa-key"></i>
                    <i class="fas fa-eye toggle-password" id="togglePassword"></i>
                </div>
            </div>

            <button type="submit" class="btn-login">
                <span>LOGIN</span>
                <i class="fas fa-arrow-right"></i>
            </button>

            <div style="text-align: center; margin-top: 5px; display: flex; justify-content: center; gap: 10px;">
                <a href="https://wa.me/62817130791?text=Halo%20Admin%20HSSE,%20saya%20butuh%20bantuan%20terkait%20login%20aplikasi." target="_blank" class="btn-wa">
                    <i class="fab fa-whatsapp"></i>
                    <span>Admin</span>
                </a>
                <a href="download/hsse-mobile.apk" class="btn-apk" download>
                    <i class="fas fa-mobile-alt"></i>
                    <span>Download APK</span>
                </a>
            </div>
        </form>

        <div class="footer-note">
            &copy; <?= date('Y') ?> HSSE ULTG Babat
        </div>
    </div>

    <script>
        const togglePassword = document.querySelector('#togglePassword');
        const password = document.querySelector('#password');

        togglePassword.addEventListener('click', function (e) {
            const type = password.getAttribute('type') === 'password' ? 'text' : 'password';
            password.setAttribute('type', type);
            this.classList.toggle('fa-eye-slash');
        });

        document.addEventListener('DOMContentLoaded', function() {
            const urlParams = new URLSearchParams(window.location.search);
            
            if (urlParams.get('msg') === 'duplicate_session') {
                Swal.fire({
                    icon: 'warning',
                    title: 'Sesi Berakhir',
                    text: 'Akun Anda baru saja login dari perangkat atau browser lain. Sesi ini telah ditutup demi keamanan.',
                    confirmButtonColor: '#4e73df'
                });
            }

            if (urlParams.get('account_blocked') === '1' || urlParams.get('msg') === 'account_blocked') {
                Swal.fire({
                    icon: 'error',
                    title: 'Akun Terblokir',
                    text: 'Anda telah salah memasukkan password sebanyak 3 kali. Akun Anda dinonaktifkan demi keamanan. Hubungi Admin HSSE.',
                    confirmButtonColor: '#e74a3b'
                });
            }

            if (urlParams.get('msg') === 'wrong_password') {
                const left = urlParams.get('left');
                Swal.fire({
                    icon: 'error',
                    title: 'Password Salah',
                    text: 'Password yang Anda masukkan salah. Sisa percobaan: ' + (left ? left : '0'),
                    confirmButtonColor: '#f6c23e'
                });
            }

            if (urlParams.get('timeout') === '1') {
                Swal.fire({
                    icon: 'info',
                    title: 'Sesi Habis',
                    text: 'Sesi Anda telah berakhir karena tidak ada aktivitas selama 30 menit. Silakan login kembali.',
                    confirmButtonColor: '#4e73df'
                });
            }
        });
    </script>
</body>

</html>