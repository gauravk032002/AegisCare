<?php
require_once 'includes/auth.php';
aegis_start_session();
require_once 'includes/db_connect.php';

// FETCH APPROVED DOCTORS ONLY (pending and rejected accounts are excluded)
try {
    $stmt = $pdo->query("SELECT id, name, speciality, experience, profile_image, joining_date FROM users WHERE LOWER(TRIM(role)) = 'doctor' AND LOWER(TRIM(status)) = 'approved' ORDER BY name ASC");
    $doctors = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Home doctor roster fetch error: ' . $e->getMessage());
    $doctors = [];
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
    <title>AegisCare Medical | Exceptional Patient Care</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">

    <style>
       :root {
            --overlay-gradient: linear-gradient(
                rgba(255, 255, 255, 0.55),
                rgba(248, 249, 250, 0.75)
            );

            --bg-card: rgba(255, 255, 255, 0.85);
            --bg-glass: rgba(255, 255, 255, 0.85);

            --text-main: #0f172a;
            --text-muted: #475569;

            --theme-primary: #00796b;
            --theme-hover: #004d40;

            --border-color: rgba(0,0,0,0.1);

            --shadow-sm: 0 8px 32px rgba(0,0,0,0.05);
            --shadow-hover: 0 15px 35px rgba(0,121,107,0.2);
        }

        [data-theme="dark"] {
            --overlay-gradient: linear-gradient(rgba(15, 23, 42, 0.85), rgba(0, 77, 64, 0.9));
            --bg-card: rgba(30, 41, 59, 0.85);
            --bg-glass: rgba(15, 23, 42, 0.75);
            --text-main: #f8fafc;
            --text-muted: #cbd5e1;
            --theme-primary: #14b8a6;
            --theme-hover: #0d9488;
            --border-color: rgba(255,255,255,0.1);
            --shadow-sm: 0 8px 32px rgba(0,0,0,0.3);
            --shadow-hover: 0 15px 35px rgba(20, 184, 166, 0.3);
        }

        .text-main { color: var(--text-main) !important; }
        .text-muted { color: var(--text-muted) !important; }
        h1, h2, h3, h4, h5, h6, p { color: var(--text-main); }

        body {
            font-family: 'Segoe UI', system-ui, sans-serif;
            color: var(--text-main);
            transition: color 0.4s ease;
            overflow-x: hidden;
            background-image: var(--overlay-gradient), url('https://images.pexels.com/photos/9741530/pexels-photo-9741530.jpeg');
            background-size: cover;
            background-attachment: fixed;
            background-position: center;
        }

        .navbar { background-color: var(--bg-glass); backdrop-filter: blur(15px); border-bottom: 1px solid var(--border-color); transition: all 0.4s ease; }
        .navbar-brand { color: var(--theme-primary) !important; font-weight: 800; font-size: 1.5rem; }
        .nav-link { color: var(--text-main) !important; margin-left: 10px; font-weight: 600; transition: 0.3s; }
        .nav-link:hover { color: var(--theme-primary) !important; transform: translateY(-2px); }
        .theme-toggle { background: transparent; border: 1px solid var(--border-color); color: var(--text-main); font-size: 1.2rem; border-radius: 50%; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.3s; }
        .theme-toggle:hover { background-color: var(--theme-primary); color: white; border-color: var(--theme-primary); }

        .hero-section { padding: 180px 0 120px; }
        .hero-title { font-size: clamp(3rem, 6vw, 4.5rem); font-weight: 900; line-height: 1.1; letter-spacing: -1px; margin-bottom: 20px; text-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .hero-subtitle { font-size: 1.25rem; color: var(--text-main); font-weight: 600; margin-bottom: 40px; max-width: 700px; }

        .btn-theme { background: linear-gradient(45deg, var(--theme-primary), var(--theme-hover)); color: white !important; border: none; padding: 12px 30px; font-weight: 600; border-radius: 50px; transition: all 0.3s ease; }
        .btn-theme:hover { transform: translateY(-3px); box-shadow: 0 10px 20px rgba(0, 121, 107, 0.4); }
        .btn-outline-theme { border: 2px solid var(--theme-primary); color: var(--text-main) !important; background: var(--bg-glass); backdrop-filter: blur(5px); padding: 10px 28px; font-weight: 600; border-radius: 50px; transition: 0.3s; }
        .btn-outline-theme:hover { background-color: var(--theme-primary); color: white !important; transform: translateY(-3px); }

        .modern-card { background-color: var(--bg-card); backdrop-filter: blur(12px); border: 1px solid var(--border-color); border-radius: 20px; box-shadow: var(--shadow-sm); padding: 30px; transition: all 0.4s ease; cursor: pointer; }
        .modern-card:hover { transform: translateY(-10px); box-shadow: var(--shadow-hover); border-color: var(--theme-primary); }
        .icon-box { width: 70px; height: 70px; background-color: rgba(20, 184, 166, 0.15); color: var(--theme-primary); border-radius: 20px; display: flex; align-items: center; justify-content: center; font-size: 2rem; margin-bottom: 20px; transition: 0.3s; }

        .reveal { opacity: 0; transform: translateY(40px); transition: all 0.8s cubic-bezier(0.5, 0, 0, 1); }
        .reveal.active { opacity: 1; transform: translateY(0); }
        .delay-1 { transition-delay: 0.1s; } .delay-2 { transition-delay: 0.2s; } .delay-3 { transition-delay: 0.3s; }

        .gallery-wrap { overflow: hidden; border-radius: 20px; position: relative; border: 1px solid var(--border-color); cursor: pointer; }
        .gallery-img { width: 100%; height: 280px; object-fit: cover; transition: transform 0.6s ease; }
        .gallery-overlay { position: absolute; inset: 0; background: rgba(0, 121, 107, 0.7); display: flex; align-items: center; justify-content: center; opacity: 0; transition: opacity 0.3s ease; }
        .gallery-wrap:hover .gallery-img { transform: scale(1.08); }
        .gallery-wrap:hover .gallery-overlay { opacity: 1; }

        .modal-content { background-color: var(--bg-card); backdrop-filter: blur(20px); border: 1px solid var(--border-color); border-radius: 20px; overflow: hidden; }
        .modal-header { border-bottom: 1px solid var(--border-color); }
        .btn-close { filter: var(--bs-btn-close-color); }
        [data-theme="dark"] .btn-close { filter: invert(1) grayscale(100%) brightness(200%); }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg sticky-top shadow-sm">
    <div class="container">
        <a class="navbar-brand" href="index.php"><i class="bi bi-heart-pulse-fill me-2"></i>AegisCare</a>
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
            <i class="bi bi-list fs-1 text-main"></i>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav mx-auto mb-2 mb-lg-0">
                <li class="nav-item"><a class="nav-link" href="#home">Home</a></li>
                <li class="nav-item"><a class="nav-link" href="#doctors">Our Doctors</a></li>
                <li class="nav-item"><a class="nav-link" href="facilities.php">Facilities</a></li>
                <li class="nav-item"><a class="nav-link" href="#contact">Contact Us</a></li>
            </ul>
            <div class="d-flex align-items-center gap-3">
                <button class="theme-toggle" id="themeToggle" title="Toggle Dark/Light Mode">
                    <i class="bi bi-moon-stars-fill" id="themeIcon"></i>
                </button>
                <a href="patient_portal.php" class="btn btn-outline-theme px-3 py-2"><i class="bi bi-person-badge me-2"></i>Patient Login</a>
                <a href="login.php" class="btn btn-theme px-3 py-2"><i class="bi bi-shield-lock me-2"></i>Staff Portal</a>
            </div>
        </div>
    </div>
</nav>

<section id="home" class="hero-section text-center">
    <div class="container reveal">
        <div class="d-inline-flex align-items-center gap-2 px-3 py-2 rounded-pill mb-4 shadow-sm" style="background: rgba(20, 184, 166, 0.15); border: 1px solid var(--theme-primary); backdrop-filter: blur(5px);">
            <span class="badge rounded-pill" style="background-color: var(--theme-primary);">Live</span>
            <span style="color: var(--theme-primary); font-weight: 700; font-size: 0.9rem;">Online Appointments Now Available</span>
        </div>

        <h1 class="hero-title text-main">Healthcare,<br>Centered Around You.</h1>
        <p class="hero-subtitle mx-auto">Experience compassionate patient care, advanced diagnostics, and seamless medical support from our dedicated team of experts.</p>

        <div class="d-flex flex-wrap justify-content-center gap-3">
            <!-- PRO FIX: Now routes to patient_portal.php -->
            <a href="patient_portal.php" class="btn btn-theme btn-lg px-4"><i class="bi bi-calendar-plus me-2"></i>Book Appointment</a>
            <a href="facilities.php" class="btn btn-outline-theme btn-lg px-4 border-2">Explore Facilities</a>
        </div>
    </div>
</section>

<!-- DOCTORS SECTION -->
<section id="doctors" class="py-5">
    <div class="container py-5">

        <div class="text-center reveal mb-5">
            <h2 class="fw-bold" style="font-size: 2.5rem;">World-Class Specialists</h2>
            <p class="text-main fw-medium">Meet the brilliant minds powering AegisCare. Click a profile to learn more.</p>
        </div>

        <div class="row justify-content-center g-4">
            <?php if (count($doctors) > 0): ?>
                <?php $delay = 1; foreach (array_slice($doctors, 0, 3) as $index => $doc): ?>
                    <div class="col-lg-4 col-md-6 reveal delay-<?php echo $delay; ?>">
                        <div class="modern-card text-center h-100" data-bs-toggle="modal" data-bs-target="#docModal<?php echo $index; ?>" style="cursor: pointer;">
                            <?php if (!empty($doc['profile_image']) && $doc['profile_image'] !== 'default.png' && file_exists($doc['profile_image'])): ?>
                                <img src="<?php echo htmlspecialchars($doc['profile_image'], ENT_QUOTES, 'UTF-8'); ?>" class="rounded-circle mb-3 shadow-sm" style="width: 80px; height: 80px; object-fit: cover;" alt="<?php echo aegis_format_doctor_name($doc['name']); ?>">
                            <?php else: ?>
                                <div class="icon-box mx-auto"><i class="bi bi-person-hearts"></i></div>
                            <?php endif; ?>
                            <h4 class="fw-bold text-main"><?php echo aegis_format_doctor_name($doc['name']); ?></h4>
                            <span class="badge mb-3" style="background: rgba(20, 184, 166, 0.15); color: var(--theme-primary);"><?php echo htmlspecialchars(!empty($doc['speciality']) ? $doc['speciality'] : 'Specialization Not Listed', ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                    </div>
                <?php $delay++; endforeach; ?>
            <?php else: ?>
                <div class="col-12 text-center text-muted reveal">
                    <div class="p-5 modern-card">
                        <i class="bi bi-people-fill fs-1 mb-3 d-block text-theme"></i>
                        <h5 class="text-main">Doctor Profiles Currently Unavailable</h5>
                        <p class="mb-0">No approved doctor profiles are currently listed. Profiles will appear here once approved by an administrator.</p>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <?php if (count($doctors) > 3): ?>
            <div class="text-center mt-5 reveal">
                <a href="our_doctors.php" class="btn btn-primary fw-bold px-5 py-3 rounded-pill shadow-sm text-decoration-none">
                    See All Doctors <i class="bi bi-arrow-right ms-2"></i>
                </a>
            </div>
        <?php endif; ?>

    </div>
</section>
<!-- FACILITIES TEASER -->
<section id="facilities" class="py-5" style="background-color: var(--bg-glass); backdrop-filter: blur(10px);">
    <div class="container py-5">
        <div class="text-center mb-5 reveal">
            <h2 class="fw-bold" style="font-size: 2.5rem;">Advanced Infrastructure</h2>
            <p class="text-main fw-medium">Equipped with state-of-the-art diagnostic and surgical technology.</p>
        </div>
        <div class="row justify-content-center g-4">
            <div class="col-md-4 reveal delay-1"><div class="gallery-wrap shadow-sm" data-bs-toggle="modal" data-bs-target="#modalMRI"><img src="https://images.unsplash.com/photo-1516549655169-df83a0774514?ixlib=rb-4.0.3&auto=format&fit=crop&w=600&q=80" class="gallery-img" alt="MRI Scanner"><div class="gallery-overlay"><i class="bi bi-zoom-in text-white fs-1"></i></div></div></div>
            <div class="col-md-4 reveal delay-2"><div class="gallery-wrap shadow-sm" data-bs-toggle="modal" data-bs-target="#modalLab"><img src="https://images.unsplash.com/photo-1581594693702-fbdc51b2763b?ixlib=rb-4.0.3&auto=format&fit=crop&w=600&q=80" class="gallery-img" alt="Laboratory"><div class="gallery-overlay"><i class="bi bi-zoom-in text-white fs-1"></i></div></div></div>
            <div class="col-md-4 reveal delay-3"><div class="gallery-wrap shadow-sm" data-bs-toggle="modal" data-bs-target="#modalRoom"><img src="https://images.unsplash.com/photo-1519494026892-80bbd2d6fd0d?q=80&w=600&auto=format&fit=crop" class="gallery-img" alt="Patient Room"><div class="gallery-overlay"><i class="bi bi-zoom-in text-white fs-1"></i></div></div></div>
        </div>

        <div class="text-center mt-5 reveal">
            <a href="facilities.php" class="btn btn-theme px-5 py-3 rounded-pill fs-5 shadow-sm">View Complete Gallery <i class="bi bi-arrow-right ms-2"></i></a>
        </div>
    </div>
</section>

<!-- CONTACT SECTION -->
<section id="contact" class="py-5" style="border-top: 1px solid var(--border-color);">
    <div class="container py-4">
        <div class="row align-items-center g-5">
            <div class="col-lg-6 reveal">
                <span class="badge mb-2" style="background: rgba(20, 184, 166, 0.15); color: var(--theme-primary);">Get In Touch</span>
                <h2 class="fw-bold text-main mb-4" style="font-size: 2.5rem;">We're Here For You 24/7</h2>
                <p class="text-muted mb-4">Whether you have a medical emergency or simply need to schedule a routine checkup, our dedicated team is standing by to assist you.</p>

                <div class="d-flex align-items-center mb-3">
                    <div class="icon-box shadow-sm me-3" style="width: 50px; height: 50px; font-size: 1.5rem; margin-bottom: 0;"><i class="bi bi-telephone-fill"></i></div>
                    <div><h6 class="fw-bold text-main mb-0">Emergency Helpline</h6><p class="text-theme fw-bold mb-0">+91 1800 123 4567</p></div>
                </div>
                <div class="d-flex align-items-center mb-3">
                    <div class="icon-box shadow-sm me-3" style="width: 50px; height: 50px; font-size: 1.5rem; margin-bottom: 0;"><i class="bi bi-envelope-fill"></i></div>
                    <div><h6 class="fw-bold text-main mb-0">Email Inquiries</h6><p class="text-muted mb-0">care@aegiscare.in</p></div>
                </div>
            </div>
            <div class="col-lg-6 reveal delay-2">
                <div class="modern-card p-4 text-center">
                    <h4 class="fw-bold text-main mb-3">Ready to see a doctor?</h4>
                    <p class="text-muted mb-4">Skip the waiting room by pre-registering your information in our secure portal.</p>
                    <a href="patient_portal.php" class="btn btn-theme w-100 py-3 mb-2"><i class="bi bi-calendar2-plus me-2"></i> Book Your Appointment</a>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- MODALS FOR DOCTORS & FACILITIES -->
<?php if (count($doctors) > 0): ?>
    <?php foreach (array_slice($doctors, 0, 3) as $index => $doc): ?>
    <div class="modal fade" id="docModal<?php echo $index; ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content shadow-lg p-4">
                <div class="text-center mb-4">
                    <?php if (!empty($doc['profile_image']) && $doc['profile_image'] !== 'default.png' && file_exists($doc['profile_image'])): ?>
                        <img src="<?php echo htmlspecialchars($doc['profile_image'], ENT_QUOTES, 'UTF-8'); ?>" class="rounded-circle mb-3 shadow-sm mx-auto" style="width: 100px; height: 100px; object-fit: cover;" alt="<?php echo aegis_format_doctor_name($doc['name']); ?>">
                    <?php else: ?>
                        <div class="icon-box mx-auto mb-3" style="width: 80px; height: 80px; font-size: 2.5rem;"><i class="bi bi-person-badge"></i></div>
                    <?php endif; ?>
                    <h3 class="text-theme fw-bold mb-1"><?php echo aegis_format_doctor_name($doc['name']); ?></h3>
                    <p class="text-muted fw-bold mb-0"><?php echo htmlspecialchars(!empty($doc['speciality']) ? $doc['speciality'] : 'Specialization Not Listed', ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
                <div class="border-top pt-3 text-start">
                    <?php if ($doc['experience'] !== null && (int)$doc['experience'] > 0): ?>
                        <p class="text-main mb-2"><i class="bi bi-briefcase me-2 text-theme"></i><strong>Experience:</strong> <?php echo (int)$doc['experience']; ?> <?php echo (int)$doc['experience'] === 1 ? 'Year' : 'Years'; ?></p>
                    <?php endif; ?>
                    <?php if (!empty($doc['joining_date'])): ?>
                        <p class="text-main mb-2"><i class="bi bi-calendar-check me-2 text-theme"></i><strong>Joined:</strong> <?php echo htmlspecialchars(date('M Y', strtotime($doc['joining_date'])), ENT_QUOTES, 'UTF-8'); ?></p>
                    <?php endif; ?>
                    <p class="small text-muted mb-3"><i class="bi bi-info-circle me-1"></i>Use the Patient Portal to schedule a consultation with this specialist.</p>
                </div>
                <div class="d-grid gap-2">
                    <a href="patient_portal.php" class="btn btn-theme w-100">Book Appointment</a>
                    <button type="button" class="btn btn-outline-theme w-100" data-bs-dismiss="modal">Close Profile</button>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
<?php endif; ?>

<div class="modal fade" id="modalMRI" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content shadow-lg"><div class="modal-header"><h5 class="modal-title fw-bold text-main"><i class="bi bi-magnet me-2 text-theme"></i>Next-Gen MRI Suite</h5><button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body p-0"><img src="https://images.unsplash.com/photo-1516549655169-df83a0774514?ixlib=rb-4.0.3&auto=format&fit=crop&w=1200&q=80" class="w-100" style="max-height: 400px; object-fit: cover;"><div class="p-4"><h5 class="fw-bold text-main mb-3">Ultra-High Resolution Imaging</h5><p class="text-main mb-0" style="opacity: 0.9;">Our state-of-the-art 3T MRI scanner provides unparalleled imaging clarity, allowing our specialists to detect anomalies earlier than ever before.</p></div></div></div></div></div>
<div class="modal fade" id="modalLab" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content shadow-lg"><div class="modal-header"><h5 class="modal-title fw-bold text-main"><i class="bi bi-bandaid me-2 text-theme"></i>Automated Pathology Lab</h5><button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body p-0"><img src="https://images.unsplash.com/photo-1581594693702-fbdc51b2763b?ixlib=rb-4.0.3&auto=format&fit=crop&w=1200&q=80" class="w-100" style="max-height: 400px; object-fit: cover;"><div class="p-4"><h5 class="fw-bold text-main mb-3">Rapid Diagnostic Results</h5><p class="text-main mb-0" style="opacity: 0.9;">AegisCare's in-house laboratory is fully automated, reducing human error and delivering critical reports directly to your physician's dashboard.</p></div></div></div></div></div>
<div class="modal fade" id="modalRoom" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content shadow-lg"><div class="modal-header"><h5 class="modal-title fw-bold text-main"><i class="bi bi-hospital me-2 text-theme"></i>Premium Recovery Suites</h5><button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body p-0"><img src="https://images.unsplash.com/photo-1519494026892-80bbd2d6fd0d?q=80&w=1200&auto=format&fit=crop" class="w-100" style="max-height: 400px; object-fit: cover;"><div class="p-4"><h5 class="fw-bold text-main mb-3">Healing, Elevated</h5><p class="text-main mb-0" style="opacity: 0.9;">Recovery requires peace. Our premium inpatient suites look and feel like luxury hotel rooms, equipped with smart-bed technology and 24/7 care.</p></div></div></div></div></div>

<footer class="pt-5 pb-4" style="background-color: var(--bg-card); backdrop-filter: blur(15px); border-top: 1px solid var(--border-color);">
    <div class="container">
        <div class="row g-4 mb-4">
            <div class="col-lg-4 col-md-6">
                <h4 class="fw-bold mb-3"><i class="bi bi-heart-pulse-fill me-2" style="color: var(--theme-primary);"></i>AegisCare</h4>
                <p class="text-muted small pe-4">AegisCare is a next-generation medical facility dedicated to providing world-class, technology-driven healthcare to our community. Your health, our priority.</p>
            </div>
            <div class="col-lg-2 col-md-6">
                <h6 class="fw-bold text-main mb-3">Quick Links</h6>
                <ul class="list-unstyled small">
                    <li class="mb-2"><a href="#home" class="text-muted text-decoration-none hover-theme">Home</a></li>
                    <li class="mb-2"><a href="#doctors" class="text-muted text-decoration-none hover-theme">Find a Doctor</a></li>
                    <li class="mb-2"><a href="facilities.php" class="text-muted text-decoration-none hover-theme">Our Facilities</a></li>
                    <li class="mb-2"><a href="patient_portal.php" class="text-muted text-decoration-none hover-theme">Book Appointment</a></li>
                </ul>
            </div>
            <div class="col-lg-3 col-md-6">
                <h6 class="fw-bold text-main mb-3">Working Hours</h6>
                <ul class="list-unstyled small text-muted">
                    <li class="mb-2 d-flex justify-content-between"><span>Mon - Fri:</span> <span>8:00 AM - 8:00 PM</span></li>
                    <li class="mb-2 d-flex justify-content-between"><span>Saturday:</span> <span>9:00 AM - 5:00 PM</span></li>
                    <li class="mb-2 d-flex justify-content-between text-theme fw-bold mt-3 border-top pt-2" style="border-color: var(--border-color) !important;"><span>Emergency:</span> <span>24/7 Open</span></li>
                </ul>
            </div>
            <div class="col-lg-3 col-md-6">
                <h6 class="fw-bold text-main mb-3">Contact Info</h6>
                <ul class="list-unstyled small text-muted">
                    <li class="mb-3 d-flex"><i class="bi bi-geo-alt me-3 text-theme fs-5"></i><span>1200 Healthcare Marg,<br>Metro City, MH 411001</span></li>
                    <li class="mb-3 d-flex align-items-center"><i class="bi bi-telephone me-3 text-theme fs-5"></i><span>+91 1800 123 4567</span></li>
                    <li class="mb-2 d-flex align-items-center"><i class="bi bi-envelope me-3 text-theme fs-5"></i><span>care@aegiscare.in</span></li>
                </ul>
            </div>
        </div>
        <div class="border-top pt-4 text-center" style="border-color: var(--border-color) !important;">
            <p class="small text-muted mb-0">&copy; <?php echo date('Y'); ?> AegisCare Medical Systems. All Rights Reserved.</p>
        </div>
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const themeToggleBtn = document.getElementById('themeToggle');
    const themeIcon = document.getElementById('themeIcon');
    const htmlElement = document.documentElement;
    const savedTheme = localStorage.getItem('aegis_theme') || 'light';

    function setTheme(theme) {
        htmlElement.setAttribute('data-theme', theme);
        localStorage.setItem('aegis_theme', theme);
        if (theme === 'dark') themeIcon.classList.replace('bi-moon-stars-fill', 'bi-brightness-high-fill');
        else themeIcon.classList.replace('bi-brightness-high-fill', 'bi-moon-stars-fill');
    }
    setTheme(savedTheme);

    themeToggleBtn.addEventListener('click', () => { setTheme(htmlElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light'); });

    const revealOnScroll = new IntersectionObserver((entries, observer) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                entry.target.classList.add('active');
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.15, rootMargin: "0px 0px -50px 0px" });

    document.querySelectorAll('.reveal').forEach(el => revealOnScroll.observe(el));
</script>
</body>
</html>