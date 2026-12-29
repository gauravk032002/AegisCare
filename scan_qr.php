<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';

// SECURITY CHECK: Only approved Admins and Receptionists can scan codes
$current_staff = aegis_require_staff($pdo, ['admin', 'reception']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR Scanner | HMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">

    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js" crossorigin="anonymous"></script>

    <style>
        body { background-color: #f4f7f6; }
        .scanner-card { border: none; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.08); }
        #reader { width: 100%; border: none !important; border-radius: 10px; overflow: hidden; }
        /* Style the library buttons to match Bootstrap */
        #reader __dashboard_section_csr button {
            background-color: #0dcaf0 !important;
            color: white !important;
            border: none !important;
            padding: 8px 20px !important;
            border-radius: 5px !important;
            font-weight: bold !important;
            margin: 10px 0 !important;
        }
    </style>
</head>
<body class="py-5">

<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-6 text-center">

            <div class="d-flex justify-content-between align-items-center mb-4 text-start">
                <div>
                    <h3 class="fw-bold text-dark mb-1"><i class="bi bi-camera me-2 text-info"></i>Digital QR Scanner</h3>
                    <p class="text-muted small mb-0">Hold the patient ID card up to the webcam to scan.</p>
                </div>
                <a href="<?php echo ($_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'reception_dashboard.php'; ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left"></i> Exit
                </a>
            </div>

            <div class="card scanner-card p-4 bg-white mb-4">
                <div class="card-body p-0">
                    <div id="reader"></div>
                </div>
            </div>

            <div id="scanner-status" class="alert alert-secondary py-2">
                <div class="spinner-border spinner-border-sm text-secondary me-2" role="status"></div>
                Awaiting camera authorization...
            </div>

        </div>
    </div>
</div>

<script>
    function onScanSuccess(decodedText, decodedResult) {
        // Stop scanning immediately upon finding a code to avoid multiple loops
        html5QrcodeScanner.clear();

        document.getElementById('scanner-status').className = "alert alert-success py-2";
        document.getElementById('scanner-status').innerHTML = "<i class='bi bi-check-circle-fill me-2'></i> Code Detected! Fetching chart...";

        console.log(`Scan result: ${decodedText}`);

        // Extract the Patient ID using a Regular Expression (finds any sequence of digits)
        const matches = decodedText.match(/\d+/);

        if (matches) {
            const patientId = matches[0];
            // Redirect seamlessly to the digital chart view page
            window.location.href = "view_patient.php?id=" + patientId;
        } else {
            alert("Scanned data recognized, but no valid Patient ID could be extracted.");
            location.reload(); // Reload page to reset the camera scanner
        }
    }

    function onScanFailure(error) {
        // This runs continuously while searching for a QR code.
        // We leave it empty so it doesn't flood the system console with logs.
    }

    // Initialize the HTML5 QR Code Scanner
    let html5QrcodeScanner = new Html5QrcodeScanner(
        "reader", { fps: 15, qrbox: { width: 250, height: 250 } }
    );

    html5QrcodeScanner.render(onScanSuccess, onScanFailure);

    // Update status text once the camera interface initializes
    setTimeout(() => {
        const scanRegion = document.getElementById('reader__scan_region');
        if (scanRegion) {
            document.getElementById('scanner-status').className = "alert alert-info py-2";
            document.getElementById('scanner-status').innerHTML = "<i class='bi bi-eye me-2'></i> Camera Active. Point lens at QR Code.";
        }
    }, 1500);
</script>

</body>
</html>