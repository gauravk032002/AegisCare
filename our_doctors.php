<?php
require_once 'includes/auth.php';
aegis_start_session();
require_once 'includes/db_connect.php';

// Handle Speciality Filter
$selected_speciality = trim((string)($_GET['speciality'] ?? ''));

// Base query for approved doctors only (pending and rejected accounts are never shown)
$query = "SELECT id, name, speciality, experience, profile_image, joining_date FROM users WHERE LOWER(TRIM(role)) = 'doctor' AND LOWER(TRIM(status)) = 'approved'";
$params = [];

// Apply filter if selected
if ($selected_speciality !== '') {
    $query .= " AND speciality = ?";
    $params[] = $selected_speciality;
}

$query .= " ORDER BY name ASC";

try {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $doctors = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch unique specialities for the dropdown filter
    $spec_stmt = $pdo->query("SELECT DISTINCT speciality FROM users WHERE LOWER(TRIM(role)) = 'doctor' AND LOWER(TRIM(status)) = 'approved' AND speciality IS NOT NULL AND speciality != '' ORDER BY speciality ASC");
    $specialities = $spec_stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    error_log('Our doctors query error: ' . $e->getMessage());
    $doctors = [];
    $specialities = [];
}

if (!function_exists('aegis_format_doctor_name')) {
    function aegis_format_doctor_name(string $name): string
    {
        $clean = trim((string)preg_replace('/^dr\.?\s+/i', '', trim($name)));
        return 'Dr. ' . htmlspecialchars($clean !== '' ? $clean : $name, ENT_QUOTES, 'UTF-8');
    }
}
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Our Medical Team | HMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        /* OFFICIAL AEGISCARE GREENISH THEME VARIABLES */
        :root {
            --bg-main: #f4f7f6; --bg-card: #ffffff; --text-main: #2c3e50; --text-muted: #6c757d;
            --theme-primary: #00796b; --border-color: rgba(0,0,0,0.08);
        }
        [data-theme="dark"] {
            --bg-main: #0f172a; --bg-card: #1e293b; --text-main: #f8fafc; --text-muted: #cbd5e1;
            --theme-primary: #14b8a6; --border-color: rgba(255,255,255,0.1);
        }

        body { background-color: var(--bg-main); color: var(--text-main); font-family: 'Segoe UI', system-ui, sans-serif; transition: background-color 0.3s, color 0.3s; }

        /* CUSTOM THEME CLASSES TO REPLACE BOOTSTRAP BLUE */
        .text-theme { color: var(--theme-primary) !important; }
        .btn-theme { background: linear-gradient(45deg, var(--theme-primary), #004d40); color: white; border: none; font-weight: 600; border-radius: 8px; }
        .btn-theme:hover { color: white; opacity: 0.9; }
        .badge-theme { background-color: rgba(0, 121, 107, 0.1); color: var(--theme-primary); border: 1px solid rgba(0, 121, 107, 0.2); }
        [data-theme="dark"] .badge-theme { background-color: rgba(20, 184, 166, 0.1); color: var(--theme-primary); border: 1px solid rgba(20, 184, 166, 0.2); }

        /* DARK MODE OVERRIDES */
        h1, h2, h3, h4, h5, h6, p, span, li { color: var(--text-main); transition: 0.3s; }
        .text-dark { color: var(--text-main) !important; }
        .text-muted { color: var(--text-muted) !important; }
        .bg-white, .bg-light { background-color: var(--bg-card) !important; transition: 0.3s; }
        [data-theme="dark"] .modal-content { background-color: var(--bg-card); border: 1px solid var(--border-color); }
        [data-theme="dark"] .btn-close { filter: invert(1) !important; opacity: 1 !important; }
        [data-theme="dark"] .filter-card { background: var(--bg-card); border-color: var(--border-color); }

        /* HERO SECTION (Updated to Green Gradient) */
        .hero-section { background: linear-gradient(135deg, var(--theme-primary) 0%, #004d40 100%); color: white; padding: 60px 0; }
        .hero-section h1, .hero-section p { color: white !important; }

        /* DOCTOR CARDS */
        .doc-card {
            border: 1px solid var(--border-color);
            border-radius: 16px;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            background: var(--bg-card);
            overflow: hidden;
            height: 100%;
            display: flex;
            flex-direction: column;
            cursor: pointer;
        }
        .doc-card:hover { transform: translateY(-8px); box-shadow: 0 15px 30px rgba(0,0,0,0.15); border-color: var(--theme-primary); }
        .doc-image-wrapper { background-color: rgba(0, 121, 107, 0.05); padding: 30px; text-align: center; border-bottom: 1px solid var(--border-color); }
        .doc-img { width: 120px; height: 120px; object-fit: cover; border-radius: 50%; border: 4px solid var(--bg-card); box-shadow: 0 4px 10px rgba(0,0,0,0.1); }
        .doc-icon-placeholder { width: 120px; height: 120px; margin: 0 auto; background: var(--bg-card); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 3rem; color: var(--theme-primary); box-shadow: 0 4px 10px rgba(0,0,0,0.1); }

        /* MODAL SPECIFICS (Updated to Greenish Tone) */
        .modal-header-custom { height: 120px; background: linear-gradient(135deg, rgba(0,121,107,0.15) 0%, rgba(0,121,107,0.02) 100%); border-bottom: none; }
        .modal-profile-img { width: 140px; height: 140px; border-width: 6px !important; margin-top: -70px; position: relative; z-index: 2; }

        /* NAVBAR & TOGGLE */
        .navbar { border-bottom: 1px solid var(--border-color); background-color: var(--bg-card) !important; transition: 0.3s; }
        .theme-toggle { background: transparent; border: 1px solid var(--border-color); color: var(--text-main); font-size: 1.2rem; border-radius: 50%; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.3s; }
        .theme-toggle:hover { background-color: var(--theme-primary); color: white !important; border-color: var(--theme-primary); }

        /* FILTER FORM */
        .filter-card { background: var(--bg-card); border: 1px solid var(--border-color); }
        .form-select { background-color: transparent !important; color: var(--text-main) !important; }
        .form-select option { background-color: var(--bg-card); color: var(--text-main); }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg py-3 sticky-top">
    <div class="container">
        <a class="navbar-brand fw-bold text-theme" href="index.php"><i class="bi bi-hospital me-2"></i>AegisCare</a>
        <div class="d-flex gap-3 align-items-center">
            <button class="theme-toggle" id="themeToggle"><i class="bi bi-moon-stars-fill" id="themeIcon"></i></button>
            <a href="index.php" class="btn btn-outline-secondary fw-bold rounded-pill px-4 d-none d-sm-block">Home</a>
            <a href="patient_portal.php" class="btn btn-theme fw-bold rounded-pill px-4">Book Appointment</a>
        </div>
    </div>
</nav>

<section class="hero-section text-center">
    <div class="container">
        <h1 class="fw-bold display-5 mb-3">Our Medical Specialists</h1>
        <p class="lead opacity-75 mb-0">Compassionate care delivered by world-class medical professionals.</p>
    </div>
</section>

<div class="container py-5">

    <div class="row justify-content-center mb-5">
        <div class="col-md-6">
            <div class="card filter-card shadow-sm rounded-pill p-2">
                <form method="GET" action="our_doctors.php" class="d-flex w-100 align-items-center">
                    <select name="speciality" class="form-select border-0 fw-bold shadow-none ps-3">
                        <option value="">All Specialities</option>
                        <?php foreach ($specialities as $spec): ?>
                            <option value="<?php echo htmlspecialchars($spec); ?>" <?php echo $selected_speciality === $spec ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($spec); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-theme rounded-pill px-4 fw-bold ms-2">Filter</button>
                </form>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <?php if (count($doctors) > 0): ?>
            <?php foreach ($doctors as $doc): ?>
                <div class="col-lg-3 col-md-4 col-sm-6">

                    <div class="doc-card shadow-sm" data-bs-toggle="modal" data-bs-target="#docModal<?php echo $doc['id']; ?>">
                        <div class="doc-image-wrapper">
                            <?php if (!empty($doc['profile_image']) && $doc['profile_image'] !== 'default.png' && file_exists($doc['profile_image'])): ?>
                                <img src="<?php echo htmlspecialchars($doc['profile_image'], ENT_QUOTES, 'UTF-8'); ?>" class="doc-img" alt="<?php echo aegis_format_doctor_name($doc['name']); ?>">
                            <?php else: ?>
                                <div class="doc-icon-placeholder"><i class="bi bi-person-heart"></i></div>
                            <?php endif; ?>
                        </div>
                        <div class="p-4 text-center flex-grow-1 d-flex flex-column justify-content-between">
                            <div>
                                <h5 class="fw-bold text-dark mb-1"><?php echo aegis_format_doctor_name($doc['name']); ?></h5>
                                <span class="badge badge-theme mb-3 px-3 py-2 rounded-pill">
                                    <?php echo htmlspecialchars(!empty($doc['speciality']) ? $doc['speciality'] : 'Specialization Not Listed', ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                                <?php if ($doc['experience'] !== null && (int)$doc['experience'] > 0): ?>
                                    <p class="text-muted small mb-0"><i class="bi bi-award me-1"></i><?php echo (int)$doc['experience']; ?> <?php echo (int)$doc['experience'] === 1 ? 'Year' : 'Years'; ?> Experience</p>
                                <?php endif; ?>
                            </div>
                            <div class="mt-4 pt-3" style="border-top: 1px solid var(--border-color);">
                                <span class="text-theme fw-bold small"><i class="bi bi-eye me-1"></i> View Profile</span>
                            </div>
                        </div>
                    </div>

                    <div class="modal fade" id="docModal<?php echo (int)$doc['id']; ?>" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">

                                <div class="modal-header modal-header-custom position-relative">
                                    <button type="button" class="btn-close position-absolute top-0 end-0 m-3 shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>

                                <div class="modal-body px-4 px-md-5 pb-5 pt-0 text-center text-md-start">
                                    <div class="row">
                                        <div class="col-md-4 text-center">
                                            <?php if (!empty($doc['profile_image']) && $doc['profile_image'] !== 'default.png' && file_exists($doc['profile_image'])): ?>
                                                <img src="<?php echo htmlspecialchars($doc['profile_image'], ENT_QUOTES, 'UTF-8'); ?>" class="doc-img modal-profile-img bg-white" alt="<?php echo aegis_format_doctor_name($doc['name']); ?>">
                                            <?php else: ?>
                                                <div class="doc-icon-placeholder modal-profile-img mx-auto bg-white"><i class="bi bi-person-heart"></i></div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="col-md-8 pt-4 pt-md-3">
                                            <h3 class="fw-bold text-dark mb-1"><?php echo aegis_format_doctor_name($doc['name']); ?></h3>
                                            <span class="badge badge-theme px-3 py-2 rounded-pill mb-3">
                                                <?php echo htmlspecialchars(!empty($doc['speciality']) ? $doc['speciality'] : 'Specialization Not Listed', ENT_QUOTES, 'UTF-8'); ?>
                                            </span>
                                            <?php if ($doc['experience'] !== null && (int)$doc['experience'] > 0): ?>
                                                <p class="text-muted fw-bold mb-0"><i class="bi bi-award me-2 text-warning"></i><?php echo (int)$doc['experience']; ?> <?php echo (int)$doc['experience'] === 1 ? 'Year' : 'Years'; ?> Experience</p>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <hr class="my-4" style="border-color: var(--border-color);">

                                    <div class="row g-4 text-start">
                                        <div class="col-md-7">
                                            <h6 class="fw-bold text-dark"><i class="bi bi-person-lines-fill me-2 text-theme"></i>Profile Details</h6>
                                            <p class="text-muted small mb-2">
                                                <strong>Name:</strong> <?php echo aegis_format_doctor_name($doc['name']); ?><br>
                                                <strong>Specialization:</strong> <?php echo htmlspecialchars(!empty($doc['speciality']) ? $doc['speciality'] : 'Not specified', ENT_QUOTES, 'UTF-8'); ?><br>
                                                <strong>Experience:</strong> <?php echo ($doc['experience'] !== null && (int)$doc['experience'] > 0) ? ((int)$doc['experience'] . ((int)$doc['experience'] === 1 ? ' Year' : ' Years')) : 'Not specified'; ?>
                                            </p>
                                            <?php if (!empty($doc['joining_date'])): ?>
                                                <p class="text-muted small mb-0"><i class="bi bi-calendar-check me-2 text-theme"></i><strong>Joined:</strong> <?php echo htmlspecialchars(date('M d, Y', strtotime($doc['joining_date'])), ENT_QUOTES, 'UTF-8'); ?></p>
                                            <?php endif; ?>
                                        </div>

                                        <div class="col-md-5">
                                            <div class="bg-light p-4 rounded-3 border" style="border-color: var(--border-color) !important;">
                                                <h6 class="fw-bold text-dark small text-uppercase"><i class="bi bi-shield-check me-2 text-theme"></i>Directory Status</h6>
                                                <p class="text-success small fw-bold mb-2"><i class="bi bi-circle-fill me-2" style="font-size: 8px;"></i>Approved Staff Profile</p>
                                                <p class="text-muted small mb-0">View available consultation dates and time slots inside the Patient Portal.</p>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="mt-5 d-flex flex-wrap gap-2 justify-content-end border-top pt-4" style="border-color: var(--border-color) !important;">
                                        <button type="button" class="btn btn-outline-secondary fw-bold px-4 rounded-pill" data-bs-dismiss="modal">Close</button>
                                        <a href="patient_portal.php?doctor_id=<?php echo (int)$doc['id']; ?>" class="btn btn-theme fw-bold px-5 rounded-pill shadow-sm">Book Session Now</a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="col-12 text-center py-5">
                <i class="bi bi-person-badge display-1 text-muted opacity-25 mb-3 d-block"></i>
                <?php if ($selected_speciality !== ''): ?>
                    <h4 class="text-muted">No specialists found for &ldquo;<?php echo htmlspecialchars($selected_speciality, ENT_QUOTES, 'UTF-8'); ?>&rdquo;</h4>
                    <p class="text-muted">Try selecting a different specialization or view all approved doctors.</p>
                    <a href="our_doctors.php" class="btn btn-theme rounded-pill px-4 mt-2">Clear Filters</a>
                <?php else: ?>
                    <h4 class="text-muted">Doctor Profiles Currently Unavailable</h4>
                    <p class="text-muted">No approved doctor profiles are currently listed. Approved doctors will appear here once added and approved by an administrator.</p>
                    <a href="index.php" class="btn btn-theme rounded-pill px-4 mt-2">Back to Home</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // DARK MODE LOGIC
    const themeToggleBtn = document.getElementById('themeToggle');
    const themeIcon = document.getElementById('themeIcon');
    const htmlElement = document.documentElement;
    const savedTheme = localStorage.getItem('aegis_theme') || 'light';

    function setTheme(theme) {
        htmlElement.setAttribute('data-theme', theme);
        localStorage.setItem('aegis_theme', theme);
        if (theme === 'dark') {
            themeIcon.classList.replace('bi-moon-stars-fill', 'bi-brightness-high-fill');
        } else {
            themeIcon.classList.replace('bi-brightness-high-fill', 'bi-moon-stars-fill');
        }
    }

    if(themeToggleBtn){
        setTheme(savedTheme);
        themeToggleBtn.addEventListener('click', () => {
            setTheme(htmlElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light');
        });
    }
</script>
</body>
</html>