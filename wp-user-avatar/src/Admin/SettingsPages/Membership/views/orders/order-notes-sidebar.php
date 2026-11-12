<?php /** @var array $order_notes */ ?>
<div class="ppress-order-notes-wrap">
    <ul class="ppress-notes">
        <?php foreach ($order_notes as $order_note) : $note_parts = explode('|', (string)$order_note['meta_value'], 2);
            // notes are stored as "date|text". One without the separator is all text, with no date.
            [$note_date, $note_text] = count($note_parts) === 2 ? $note_parts : ['', $note_parts[0]]; ?>
            <li class="ppress-note ppress-note-system ">
                <div class="ppress-note-content">
                    <?php // notes can carry links (e.g. an AffiliateWP referral) but also text from gateways and users. ?>
                    <p><?= wp_kses_post($note_text) ?></p>
                </div>
                <p class="ppress-note-meta">
                    <abbr class="ppress-note-date"><?= esc_html($note_date) ?></abbr>
                    <a data-note-id="<?= absint($order_note['meta_id']) ?>" href="#" class="ppress-delete-note" role="button"><?php esc_html_e('Delete', 'wp-user-avatar') ?></a>
                </p>
            </li>
        <?php endforeach; ?>
    </ul>
</div>