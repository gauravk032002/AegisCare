<?php
require_once 'includes/auth.php';
aegis_start_session();
require_once 'includes/db_connect.php';

/**
 * Safely formats multi-line facility descriptions into paragraphs and bullet lists.
 * Lines starting with "- " or "* " are rendered as list items; blank lines start new paragraphs.
 */
function aegis_render_facility_description(?string $text): string
{
    $text = trim((string)$text);
    if ($text === '') {
        return '<p class="text-muted mb-0">No description has been added for this facility yet. Administrators can update details from the Admin Dashboard.</p>';
    }

    $lines = preg_split("/\r\n|\n|\r/", $text);
    $html = '';
    $paragraph = [];
    $list_items = [];

    $flush_paragraph = static function () use (&$html, &$paragraph): void {
        if (!empty($paragraph)) {
            $escaped = array_map(static fn($l) => htmlspecialchars($l, ENT_QUOTES, 'UTF-8'), $paragraph);
            $html .= '<p class="facility-desc-text mb-3">' . implode('<br>', $escaped) . '</p>';
            $paragraph = [];
        }
    };

    $flush_list = static function () use (&$html, &$list_items): void {
        if (!empty($list_items)) {
            $html .= '<ul class="facility-detail-list mb-3">';
            foreach ($list_items as $item) {
                $html .= '<li>' . htmlspecialchars($item, ENT_QUOTES, 'UTF-8') . '</li>';
            }
            $html .= '</ul>';
            $list_items = [];
        }
    };

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '') {
            $flush_paragraph();
            $flush_list();
            continue;
        }
        if (preg_match('/^[-*]\s+(.+)$/', $trimmed, $m)) {
            $flush_paragraph();
            $list_items[] = $m[1];
        } else {
            $flush_list();
            $paragraph[] = $trimmed;
        }
    }

    $flush_paragraph();
    $flush_list();

    return $html;
}

// Core showcase entries using only descriptions already present in the project.
$core_facilities = [
    [
        'modal_id' => 'modalMRI',
        'card_title' => 'MRI Suite',
        'modal_title' => 'Next-Gen MRI Suite',
        'subtitle' => 'Ultra-High Resolution Imaging',
        'icon' => 'bi-magnet',
        'thumb' => 'https://images.unsplash.com/photo-1516549655169-df83a0774514?ixlib=rb-4.0.3&auto=format&fit=crop&w=600&q=80',
        'image' => 'https://images.unsplash.com/photo-1516549655169-df83a0774514?ixlib=rb-4.0.3&auto=format&fit=crop&w=1200&q=80',
        'description' => 'Our state-of-the-art 3T MRI scanner provides unparalleled imaging clarity, allowing our specialists to detect anomalies earlier than ever before.',
        'highlights' => [
            '3T MRI imaging capability',
        ],
    ],
    [
        'modal_id' => 'modalLab',
        'card_title' => 'Pathology Lab',
        'modal_title' => 'Automated Pathology Lab',
        'subtitle' => 'Rapid Diagnostic Results',
        'icon' => 'bi-bandaid',
        'thumb' => 'https://images.unsplash.com/photo-1581594693702-fbdc51b2763b?ixlib=rb-4.0.3&auto=format&fit=crop&w=600&q=80',
        'image' => 'https://images.unsplash.com/photo-1581594693702-fbdc51b2763b?ixlib=rb-4.0.3&auto=format&fit=crop&w=1200&q=80',
        'description' => "AegisCare's in-house laboratory is fully automated, reducing human error and delivering critical reports directly to your physician's dashboard.",
        'highlights' => [
            'Automated in-house laboratory processing',
            'Direct report delivery to physician dashboard',
        ],
    ],
    [
        'modal_id' => 'modalRoom',
        'card_title' => 'Recovery Suites',
        'modal_title' => 'Premium Recovery Suites',
        'subtitle' => 'Healing, Elevated',
        'icon' => 'bi-hospital',
        'thumb' => 'https://images.unsplash.com/photo-1519494026892-80bbd2d6fd0d?q=80&w=600&auto=format&fit=crop',
        'image' => 'https://images.unsplash.com/photo-1519494026892-80bbd2d6fd0d?q=80&w=1200&auto=format&fit=crop',
        'description' => 'Recovery requires peace. Our premium inpatient suites look and feel like luxury hotel rooms, equipped with smart-bed technology and 24/7 care.',
        'highlights' => [
            'Smart-bed equipped inpatient suites',
            '24/7 patient care support',
        ],
    ],
    [
        'modal_id' => 'modalSurgery',
        'card_title' => 'Robotic Surgery',
        'modal_title' => 'Robotic Surgical Suites',
        'subtitle' => 'Surgical Infrastructure',
        'icon' => 'bi-heart-pulse',
        'thumb' => 'https://images.unsplash.com/photo-1551076805-e1869033e561?q=80&w=600&auto=format&fit=crop',
        'image' => 'https://images.unsplash.com/photo-1551076805-e1869033e561?q=80&w=1200&auto=format&fit=crop',
        'description' => 'Our advanced operation theaters are equipped with state-of-the-art robotic assistance systems.',
        'highlights' => [
            'Robotic assistance surgical systems',
        ],
    ],
    [
        'modal_id' => 'modalER',
        'card_title' => 'Emergency Center',
        'modal_title' => '24/7 Emergency & Trauma',
        'subtitle' => 'Continuous Emergency Support',
        'icon' => 'bi-truck-front',
        'thumb' => 'https://images.unsplash.com/photo-1512678080530-7760d81faba6?q=80&w=600&auto=format&fit=crop',
        'image' => 'https://images.unsplash.com/photo-1512678080530-7760d81faba6?q=80&w=1200&auto=format&fit=crop',
        'description' => 'Our Level 1 Trauma Center is staffed around the clock.',
        'highlights' => [
            '24/7 staffing and trauma availability',
        ],
    ],
    [
        'modal_id' => 'modalICU',
        'card_title' => 'ICU Ward',
        'modal_title' => 'Intensive Care Unit',
        'subtitle' => 'Critical Care Monitoring',
        'icon' => 'bi-activity',
        'thumb' => 'https://images.unsplash.com/photo-1631549916768-4119b2e5f926?q=80&w=600&auto=format&fit=crop',
        'image' => 'https://images.unsplash.com/photo-1631549916768-4119b2e5f926?q=80&w=1200&auto=format&fit=crop',
        'description' => 'The AegisCare ICU features centralized digital monitoring systems.',
        'highlights' => [
            'Centralized digital monitoring systems',
        ],
    ],
];

// Fetch dynamic gallery images uploaded by the admin
try {
    $gallery_stmt = $pdo->query("SELECT id, title, description, image_path, uploaded_at FROM facility_gallery ORDER BY uploaded_at DESC");
    $dynamic_facilities = $gallery_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Facilities fetch error: ' . $e->getMessage());
    $dynamic_facilities = [];
}
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Our Facilities | AegisCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">

    <style>
        :root {
            --overlay-gradient: linear-gradient(rgba(255, 255, 255, 0.45), rgba(248, 249, 250, 0.65));
            --bg-card: rgba(255, 255, 255, 0.8);
            --bg-glass: rgba(255, 255, 255, 0.7);
            --text-main: #2c3e50;
            --text-muted: #546e7a;
            --theme-primary: #00796b;
            --theme-hover: #004d40;
            --border-color: rgba(0,0,0,0.1);
        }
        [data-theme="dark"] {
            --overlay-gradient: linear-gradient(rgba(15, 23, 42, 0.85), rgba(0, 77, 64, 0.9));
            --bg-card: rgba(30, 41, 59, 0.7);
            --bg-glass: rgba(15, 23, 42, 0.6);
            --text-main: #f1f5f9;
            --text-muted: #cbd5e1;
            --theme-primary: #14b8a6;
            --theme-hover: #0d9488;
            --border-color: rgba(255,255,255,0.1);
        }

        .text-main { color: var(--text-main) !important; }
        .text-muted { color: var(--text-muted) !important; }
        .text-theme { color: var(--theme-primary) !important; }
        h1, h2, h3, h4, h5, h6, p { color: var(--text-main); }

        body { font-family: 'Segoe UI', system-ui, sans-serif; color: var(--text-main); background-image: var(--overlay-gradient), url('https://images.pexels.com/photos/9741530/pexels-photo-9741530.jpeg'); background-size: cover; background-attachment: fixed; }
        a { text-decoration: none; }

        .navbar { background-color: var(--bg-glass); backdrop-filter: blur(15px); border-bottom: 1px solid var(--border-color); }
        .navbar-brand { color: var(--theme-primary) !important; font-weight: 800; font-size: 1.5rem; }

        .gallery-wrap { overflow: hidden; border-radius: 20px; position: relative; border: 1px solid var(--border-color); cursor: pointer; box-shadow: 0 8px 32px rgba(0,0,0,0.05); }
        .gallery-img { width: 100%; height: 300px; object-fit: cover; transition: transform 0.6s ease; }
        .gallery-placeholder { width: 100%; height: 300px; display: flex; align-items: center; justify-content: center; background: var(--bg-glass); color: var(--theme-primary); font-size: 3.5rem; }
        .gallery-overlay { position: absolute; inset: 0; background: rgba(0, 121, 107, 0.85); display: flex; flex-direction: column; align-items: center; justify-content: center; opacity: 0; transition: opacity 0.3s ease; padding: 1.25rem; }
        .overlay-snippet { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: break-word; }
        .gallery-wrap:hover .gallery-img { transform: scale(1.08); }
        .gallery-wrap:hover .gallery-overlay { opacity: 1; }

        .modal-content { background-color: var(--bg-card); backdrop-filter: blur(20px); border: 1px solid var(--border-color); border-radius: 20px; overflow: hidden; }
        .modal-header { border-bottom: 1px solid var(--border-color); }
        .facility-modal-img { width: 100%; max-height: 360px; object-fit: cover; display: block; }
        .facility-desc-text { color: var(--text-main); line-height: 1.75; overflow-wrap: break-word; word-break: break-word; white-space: normal; }
        .facility-section-label { font-size: 0.78rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--theme-primary); margin-bottom: 0.5rem; }
        .facility-detail-list { padding-left: 1.25rem; color: var(--text-main); line-height: 1.7; overflow-wrap: break-word; }
        .facility-detail-list li { margin-bottom: 0.35rem; }
        .facility-meta-box { background-color: var(--bg-glass); border: 1px solid var(--border-color); border-radius: 12px; padding: 1rem 1.25rem; }
        .btn-close { filter: var(--bs-btn-close-color); }
        [data-theme="dark"] .btn-close { filter: invert(1) grayscale(100%) brightness(200%); }

        @media (max-width: 576px) {
            .facility-modal-img { max-height: 240px; }
            .gallery-img, .gallery-placeholder { height: 240px; }
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg sticky-top shadow-sm py-3">
    <div class="container">
        <a class="navbar-brand" href="index.php"><i class="bi bi-heart-pulse-fill me-2"></i>AegisCare</a>
        <a href="index.php" class="btn btn-outline-theme rounded-pill px-4 fw-bold" style="border: 1px solid var(--theme-primary); color: var(--theme-primary);"><i class="bi bi-arrow-left me-2"></i>Back to Home</a>
    </div>
</nav>

<div class="container py-5">
    <div class="text-center mb-5">
        <span class="badge rounded-pill mb-3 px-3 py-2" style="background-color: rgba(20, 184, 166, 0.15); color: var(--theme-primary);">Complete Gallery</span>
        <h1 class="fw-bold text-main" style="font-size: clamp(2rem, 4vw, 3rem);">World-Class Infrastructure</h1>
        <p class="text-muted mx-auto" style="max-width: 600px;">Explore the technology, surgical suites, and comfort-driven patient rooms that make AegisCare a leader in modern medicine.</p>
    </div>

    <!-- THE 6 CORE FACILITIES -->
    <div class="row g-4 mb-5">
        <?php foreach ($core_facilities as $fac): ?>
            <div class="col-md-4 col-sm-6">
                <div class="gallery-wrap" data-bs-toggle="modal" data-bs-target="#<?php echo htmlspecialchars($fac['modal_id'], ENT_QUOTES, 'UTF-8'); ?>">
                    <img src="<?php echo htmlspecialchars($fac['thumb'], ENT_QUOTES, 'UTF-8'); ?>" class="gallery-img" alt="<?php echo htmlspecialchars($fac['modal_title'], ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="gallery-overlay">
                        <i class="bi bi-zoom-in text-white fs-1 mb-2"></i>
                        <h5 class="text-white fw-bold text-center"><?php echo htmlspecialchars($fac['card_title'], ENT_QUOTES, 'UTF-8'); ?></h5>
                        <p class="text-white text-center small mb-0 overlay-snippet"><?php echo htmlspecialchars($fac['subtitle'], ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- DYNAMIC FACILITIES UPLOADED BY ADMIN -->
    <?php if (count($dynamic_facilities) > 0): ?>
        <div class="text-center mt-5 mb-4">
            <h3 class="fw-bold text-main border-bottom pb-3 d-inline-block" style="border-color: var(--border-color) !important;">Additional Medical Equipment &amp; Wards</h3>
        </div>
        <div class="row g-4 mb-5">
            <?php foreach ($dynamic_facilities as $index => $fac): ?>
                <?php
                    $has_image = !empty($fac['image_path']) && file_exists($fac['image_path']);
                    $safe_title = htmlspecialchars($fac['title'], ENT_QUOTES, 'UTF-8');
                    $safe_desc_snippet = htmlspecialchars(trim((string)($fac['description'] ?? '')), ENT_QUOTES, 'UTF-8');
                ?>
                <div class="col-md-4 col-sm-6">
                    <div class="gallery-wrap" data-bs-toggle="modal" data-bs-target="#dynamicModal<?php echo (int)$index; ?>">
                        <?php if ($has_image): ?>
                            <img src="<?php echo htmlspecialchars($fac['image_path'], ENT_QUOTES, 'UTF-8'); ?>" class="gallery-img" alt="<?php echo $safe_title; ?>">
                        <?php else: ?>
                            <div class="gallery-placeholder"><i class="bi bi-building"></i></div>
                        <?php endif; ?>
                        <div class="gallery-overlay">
                            <i class="bi bi-zoom-in text-white fs-1 mb-2"></i>
                            <h5 class="text-white fw-bold text-center mb-1"><?php echo $safe_title; ?></h5>
                            <?php if ($safe_desc_snippet !== ''): ?>
                                <p class="text-white text-center small mb-0 overlay-snippet"><?php echo $safe_desc_snippet; ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Dynamic Modal -->
                <div class="modal fade" id="dynamicModal<?php echo (int)$index; ?>" tabindex="-1" aria-labelledby="dynamicModalLabel<?php echo (int)$index; ?>" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                        <div class="modal-content shadow-lg">
                            <div class="modal-header">
                                <h5 class="modal-title fw-bold text-main" id="dynamicModalLabel<?php echo (int)$index; ?>">
                                    <i class="bi bi-check2-circle me-2 text-theme"></i><?php echo $safe_title; ?>
                                </h5>
                                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body p-0">
                                <?php if ($has_image): ?>
                                    <img src="<?php echo htmlspecialchars($fac['image_path'], ENT_QUOTES, 'UTF-8'); ?>" class="facility-modal-img" alt="<?php echo $safe_title; ?>">
                                <?php endif; ?>
                                <div class="p-4">
                                    <div class="facility-section-label">Facility &amp; Equipment Details</div>
                                    <?php echo aegis_render_facility_description($fac['description'] ?? ''); ?>

                                    <?php if (!empty($fac['uploaded_at'])): ?>
                                        <div class="border-top pt-3 mt-3 small text-muted" style="border-color: var(--border-color) !important;">
                                            <i class="bi bi-calendar3 me-1"></i>Last updated: <?php echo htmlspecialchars(date('M d, Y', strtotime($fac['uploaded_at'])), ENT_QUOTES, 'UTF-8'); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="modal-footer border-top" style="border-color: var(--border-color) !important;">
                                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">Close</button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</div>

<!-- CORE MODALS -->
<?php foreach ($core_facilities as $fac): ?>
<div class="modal fade" id="<?php echo htmlspecialchars($fac['modal_id'], ENT_QUOTES, 'UTF-8'); ?>" tabindex="-1" aria-labelledby="<?php echo htmlspecialchars($fac['modal_id'], ENT_QUOTES, 'UTF-8'); ?>Label" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content shadow-lg">
            <div class="modal-header">
                <h5 class="modal-title fw-bold text-main" id="<?php echo htmlspecialchars($fac['modal_id'], ENT_QUOTES, 'UTF-8'); ?>Label">
                    <i class="bi <?php echo htmlspecialchars($fac['icon'], ENT_QUOTES, 'UTF-8'); ?> me-2 text-theme"></i><?php echo htmlspecialchars($fac['modal_title'], ENT_QUOTES, 'UTF-8'); ?>
                </h5>
                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <img src="<?php echo htmlspecialchars($fac['image'], ENT_QUOTES, 'UTF-8'); ?>" class="facility-modal-img" alt="<?php echo htmlspecialchars($fac['modal_title'], ENT_QUOTES, 'UTF-8'); ?>">
                <div class="p-4">
                    <div class="facility-section-label">Overview</div>
                    <h5 class="fw-bold text-main mb-2"><?php echo htmlspecialchars($fac['subtitle'], ENT_QUOTES, 'UTF-8'); ?></h5>
                    <?php echo aegis_render_facility_description($fac['description']); ?>

                    <?php if (!empty($fac['highlights'])): ?>
                        <div class="facility-meta-box mt-3">
                            <div class="facility-section-label"><i class="bi bi-list-check me-1"></i>Documented Highlights</div>
                            <ul class="facility-detail-list mb-0">
                                <?php foreach ($fac['highlights'] as $item): ?>
                                    <li><?php echo htmlspecialchars($item, ENT_QUOTES, 'UTF-8'); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <p class="small text-muted mt-3 mb-0">
                        <i class="bi bi-info-circle me-1"></i>Detailed instrument specifications, service lists, and schedules can be added and maintained through the Admin Dashboard &rarr; Content Manager.
                    </p>
                </div>
            </div>
            <div class="modal-footer border-top" style="border-color: var(--border-color) !important;">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const savedTheme = localStorage.getItem('aegis_theme') || 'light';
    document.documentElement.setAttribute('data-theme', savedTheme);
</script>
</body>
</html>