<?php
/**
 * Printable certificate and public verification page.
 *
 * Use the "ppress_lms_certificate_template" filter to load your own template.
 *
 * @var \ProfilePress\Core\LMS\Course $course
 * @var array $placeholders
 * @var array $settings
 * @var string $code
 * @var bool $is_owner
 */

use ProfilePress\Core\LMS\Certificates\Certificates;

if ( ! defined('ABSPATH')) {
    exit;
}

$replace = function ($text, $highlight = false) use ($placeholders) {
    $pairs = [];
    foreach ($placeholders as $tag => $value) {
        $pairs[$tag] = $highlight ? '<strong>' . esc_html($value) . '</strong>' : esc_html($value);
    }

    return strtr(esc_html($text), $pairs);
};

$logo    = ! empty($settings['logo']) ? $settings['logo'] : get_site_icon_url(160);
$url     = add_query_arg(Certificates::QUERY_VAR, $code, home_url('/'));
$title   = sprintf('%s — %s', $placeholders['{student_name}'], $placeholders['{course_title}']);
$accent  = $settings['accent'];
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?php echo esc_html($title); ?></title>
    <meta property="og:title" content="<?php echo esc_attr($title); ?>">
    <meta property="og:description" content="<?php echo esc_attr(sprintf(__('%1$s completed %2$s.', 'wp-user-avatar'), $placeholders['{student_name}'], $placeholders['{course_title}'])); ?>">
    <style>
        :root {
            --accent: <?php echo esc_html($accent); ?>;
            --ink: #0f172a;
            --muted: #64748b;
        }

        * {
            box-sizing: border-box;
        }

        html, body {
            margin: 0;
            background: #e2e8f0;
            color: var(--ink);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 16px;
        }

        .verified {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 14px;
            font-weight: 600;
            color: #166534;
            background: #dcfce7;
            padding: 6px 12px;
            border-radius: 999px;
        }

        .btn {
            appearance: none;
            border: 1px solid #cbd5e1;
            background: #fff;
            color: var(--ink);
            border-radius: 8px;
            padding: 9px 16px;
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }

        .btn-primary {
            background: var(--accent);
            border-color: var(--accent);
            color: #fff;
        }

        .sheet-wrap {
            padding: 0 16px 40px;
        }

        .sheet {
            position: relative;
            width: 100%;
            max-width: 1040px;
            aspect-ratio: 297 / 210;
            margin: 0 auto;
            background: #fff;
            box-shadow: 0 20px 50px rgba(15, 23, 42, .15);
            padding: 3.2%;
            container-type: inline-size;
        }

        .frame {
            height: 100%;
            border: 2px solid var(--accent);
            outline: 1px solid color-mix(in srgb, var(--accent) 35%, #fff);
            outline-offset: -10px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            text-align: center;
            padding: 5% 8% 4%;
        }

        .logo {
            height: 7cqw;
            max-height: 72px;
            width: auto;
        }

        .eyebrow {
            font-size: 1.5cqw;
            letter-spacing: .3em;
            text-transform: uppercase;
            color: var(--accent);
            font-weight: 700;
            margin: 1.5cqw 0 0;
        }

        .presented {
            font-size: 1.4cqw;
            color: var(--muted);
            margin: 2.5cqw 0 .6cqw;
        }

        .name {
            font-family: Georgia, "Times New Roman", serif;
            font-size: 5.2cqw;
            line-height: 1.1;
            margin: 0;
            padding-bottom: 1.2cqw;
            border-bottom: 1px solid #e2e8f0;
            min-width: 50%;
        }

        .body {
            font-size: 1.75cqw;
            line-height: 1.6;
            max-width: 80%;
            margin: 2cqw auto 0;
        }

        .footer {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            width: 100%;
            gap: 4%;
            font-size: 1.2cqw;
            color: var(--muted);
        }

        .signature {
            min-width: 30%;
            text-align: center;
        }

        .signature-name {
            font-family: Georgia, "Times New Roman", serif;
            font-style: italic;
            font-size: 2.2cqw;
            color: var(--ink);
            border-bottom: 1px solid #94a3b8;
            padding-bottom: .4cqw;
            margin-bottom: .5cqw;
        }

        .meta {
            text-align: left;
            line-height: 1.6;
        }

        .meta strong {
            color: var(--ink);
        }

        .seal {
            width: 8cqw;
            height: 8cqw;
            border-radius: 50%;
            border: .3cqw solid var(--accent);
            outline: .15cqw solid color-mix(in srgb, var(--accent) 35%, #fff);
            outline-offset: .5cqw;
            color: var(--accent);
            display: grid;
            place-items: center;
            flex: none;
        }

        .seal svg {
            width: 55%;
            height: 55%;
        }

        @media print {
            @page {
                size: A4 landscape;
                margin: 0;
            }

            html, body {
                background: #fff;
            }

            .toolbar {
                display: none;
            }

            .sheet-wrap {
                padding: 0;
            }

            .sheet {
                box-shadow: none;
                max-width: none;
                width: 297mm;
                height: 210mm;
                aspect-ratio: auto;
            }
        }
    </style>
</head>
<body>
<div class="toolbar">
    <span class="verified">&#10003; <?php esc_html_e('Verified certificate', 'wp-user-avatar'); ?></span>
    <button type="button" class="btn btn-primary" onclick="window.print()"><?php esc_html_e('Download PDF', 'wp-user-avatar'); ?></button>
    <button type="button" class="btn" id="ppress-copy-link" data-url="<?php echo esc_url($url); ?>" data-copied="<?php esc_attr_e('Link copied', 'wp-user-avatar'); ?>"><?php esc_html_e('Copy link', 'wp-user-avatar'); ?></button>
    <?php if ($is_owner) : ?>
        <a class="btn" href="<?php echo esc_url($course->get_permalink()); ?>"><?php esc_html_e('Back to course', 'wp-user-avatar'); ?></a>
    <?php endif; ?>
</div>

<div class="sheet-wrap">
    <div class="sheet">
        <div class="frame">
            <div>
                <?php if ($logo) : ?>
                    <img class="logo" src="<?php echo esc_url($logo); ?>" alt="<?php echo esc_attr($placeholders['{site_name}']); ?>">
                <?php endif; ?>
                <p class="eyebrow"><?php echo esc_html($settings['heading']); ?></p>
            </div>

            <div>
                <p class="presented"><?php esc_html_e('This is to certify that', 'wp-user-avatar'); ?></p>
                <h1 class="name"><?php echo esc_html($placeholders['{student_name}']); ?></h1>
                <p class="body"><?php echo $replace($settings['body'], true); ?></p>
            </div>

            <div class="footer">
                <div class="meta">
                    <div><?php esc_html_e('Issued', 'wp-user-avatar'); ?>: <strong><?php echo esc_html($placeholders['{completion_date}']); ?></strong></div>
                    <div><?php esc_html_e('Certificate ID', 'wp-user-avatar'); ?>: <strong><?php echo esc_html(strtoupper($code)); ?></strong></div>
                    <div><?php echo esc_html(preg_replace('#^https?://#', '', $url)); ?></div>
                </div>
                <div class="seal" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="6"/><polyline points="8.21 13.89 7 22 12 19 17 22 15.79 13.88"/><polyline points="9.5 8 11.2 9.7 14.5 6.4"/></svg>
                </div>
                <?php if ( ! empty($settings['signature'])) : ?>
                    <div class="signature">
                        <div class="signature-name"><?php echo esc_html($settings['signature']); ?></div>
                        <div><?php echo esc_html($settings['signer']); ?></div>
                    </div>
                <?php else : ?>
                    <div class="signature"></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<script>
    (function () {
        var btn = document.getElementById('ppress-copy-link');
        if (!btn || !navigator.clipboard) return;
        btn.addEventListener('click', function () {
            navigator.clipboard.writeText(btn.getAttribute('data-url')).then(function () {
                var label = btn.textContent;
                btn.textContent = btn.getAttribute('data-copied');
                setTimeout(function () {
                    btn.textContent = label;
                }, 2000);
            });
        });
    })();
</script>
</body>
</html>
