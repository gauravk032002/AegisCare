<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';

// Must be logged in as a valid patient to complete profile
$authenticated_patient = aegis_require_patient($pdo);

$success = false;
$ticket_data = [];
$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['complete_profile'])) {
    aegis_verify_csrf();
    $age = (int)$_POST['age'];
    $gender = $_POST['gender'];
    $weight = trim($_POST['weight']);
    $blood_group = $_POST['blood_group'];
    $address = trim($_POST['address']);

    try {
        $stmt = $pdo->prepare("UPDATE patients SET age = ?, gender = ?, weight = ?, blood_group = ?, address = ? WHERE patient_id = ?");
        $stmt->execute([$age, $gender, $weight, $blood_group, $address, $_SESSION['patient_id']]);

        $success = true;
        $ticket_data = [
            'id' => 'AEG-PT-' . str_pad($_SESSION['patient_id'], 4, '0', STR_PAD_LEFT),
            'name' => $_SESSION['patient_name'],
            'age' => $age, 'gender' => $gender, 'weight' => $weight . ' kg',
            'blood' => $blood_group, 'date' => date('M d, Y - h:i A')
        ];

    } catch (PDOException $e) {
        error_log('AegisCare complete profile error: ' . $e->getMessage());
        $error_message = 'Unable to save your medical profile right now. Please try again later.';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Complete Medical Profile | AegisCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background-color: #f8f9fa; font-family: 'Segoe UI', sans-serif; background-image: radial-gradient(rgba(0,0,0,0.05) 1px, transparent 1px); background-size: 30px 30px; }
        .modern-card { background: white; border-radius: 20px; box-shadow: 0 8px 32px rgba(0,0,0,0.05); padding: 40px; }
        .btn-theme { background: linear-gradient(45deg, #00796b, #004d40); color: white; border-radius: 50px; padding: 12px; border: none; }
        .btn-outline-theme { background: transparent; color: #00796b; border: 2px solid #00796b; border-radius: 50px; padding: 10px 20px; font-weight: 600; transition: 0.2s; }
        .btn-outline-theme:hover { background: #00796b; color: white; }
        .ticket-card { background: white; border-radius: 20px; overflow: hidden; box-shadow: 0 20px 40px rgba(0,0,0,0.1); border: 2px solid #00796b; position: relative; }
        .ticket-header { background: linear-gradient(45deg, #00796b, #004d40); color: white; padding: 20px 30px; text-align: center; }
        @media print { body * { visibility: hidden; } #printableTicket, #printableTicket * { visibility: visible; } #printableTicket { position: absolute; left: 50%; top: 50px; transform: translateX(-50%); width: 100%; max-width: 600px; box-shadow: none !important; } .no-print { display: none !important; } }
    </style>
</head>
<body>

<nav class="navbar py-3 shadow-sm bg-white no-print mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold" style="color: #00796b;" href="index.php"><i class="bi bi-heart-pulse-fill me-2"></i>AegisCare</a>
        <a href="patient_portal.php" class="btn btn-sm btn-outline-secondary rounded-pill fw-bold"><i class="bi bi-arrow-left me-1"></i> Back to Portal</a>
    </div>
</nav>

<div class="container pb-5">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <?php if (!$success): ?>
            <div class="modern-card no-print">
                <h3 class="fw-bold mb-1 text-center">Complete Medical Profile</h3>
                <p class="text-muted text-center mb-4">We need a few more medical details before you can book appointments.</p>

                <?php if($error_message): ?>
                    <div class="alert alert-danger shadow-sm rounded-3"><?php echo $error_message; ?></div>
                <?php endif; ?>

                <form method="POST">
                    <?php echo aegis_csrf_field(); ?>
                    <div class="row mb-3 g-3">
                        <div class="col-md-4">
                            <label class="form-label text-muted fw-bold small text-uppercase">Age</label>
                            <input type="number" name="age" class="form-control bg-light" min="0" max="120" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-muted fw-bold small text-uppercase">Gender</label>
                            <!-- PRO FIX: Neutral Default & 3 Options -->
                            <select name="gender" class="form-select bg-light" required>
                                <option value="" disabled selected>-- Select Gender --</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-muted fw-bold small text-uppercase">Weight (kg)</label>
                            <input type="number" step="0.1" name="weight" class="form-control bg-light" min="0" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted fw-bold small text-uppercase">Blood Group</label>
                        <!-- PRO FIX: Neutral Default for Blood Group -->
                        <select name="blood_group" class="form-select bg-light" required>
                            <option value="" disabled selected>-- Select Blood Group --</option>
                            <option value="A+">A+</option>
                            <option value="A-">A-</option>
                            <option value="B+">B+</option>
                            <option value="B-">B-</option>
                            <option value="AB+">AB+</option>
                            <option value="AB-">AB-</option>
                            <option value="O+">O+</option>
                            <option value="O-">O-</option>
                            <option value="Unknown">Unknown</option>
                        </select>
                    </div>
                    <div class="mb-4">
                        <label class="form-label text-muted fw-bold small text-uppercase">Home Address</label>
                        <textarea name="address" class="form-control bg-light" rows="2" required></textarea>
                    </div>
                    <button type="submit" name="complete_profile" class="btn btn-theme w-100 fw-bold fs-5">Save Profile & Get Pass</button>
                </form>
            </div>
            <?php else: ?>
            <div class="d-flex flex-column align-items-center">
                <h4 class="text-success fw-bold mb-4 no-print"><i class="bi bi-check-circle-fill me-2"></i>Profile Complete!</h4>
                <div class="ticket-card w-100" id="printableTicket">
                    <div class="ticket-header"><h4 class="fw-bold mb-0 text-white">AegisCare Medical Pass</h4></div>
                    <div class="p-4 row align-items-center">
                        <div class="col-8">
                            <h3 class="fw-bold text-dark"><?php echo htmlspecialchars($ticket_data['name']); ?></h3>
                            <p class="fw-bold text-success fs-5 mb-1"><?php echo htmlspecialchars($ticket_data['id']); ?></p>
                            <p class="text-muted mb-0"><?php echo htmlspecialchars($ticket_data['age']); ?> Yrs • <?php echo htmlspecialchars($ticket_data['gender']); ?> • <?php echo htmlspecialchars($ticket_data['weight']); ?></p>
                        </div>
                        <div class="col-4 text-center">
                            <img src="https://api.qrserver.com/v1/create-qr-code/?size=100x100&data=<?php echo urlencode($ticket_data['id']); ?>" class="border p-1 rounded">
                        </div>
                    </div>
                </div>
                <div class="d-flex gap-3 mt-4 w-100 no-print">
                    <button onclick="window.print()" class="btn btn-outline-theme flex-grow-1"><i class="bi bi-printer me-2"></i> Print Pass</button>
                    <a href="patient_portal.php" class="btn btn-theme flex-grow-1 fw-bold">Return to Dashboard</a>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>