<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The pipeline board in the Advisor Hub: every stage as a column, every person as a card, and a way to
 * move a person from one stage to the next. Part of the Contacts tab (view "board"), on Lite and Pro.
 *
 * Moving a card works three ways: drag it to another column, or open "Move" on the card and choose a
 * stage, or change the status on the person's own page. The first needs a script; the others do not.
 *
 * The stages themselves (names, order, adding and taking away) are on the "stages" view, kept by
 * YourPWR_Pipeline. Everything here is for the logged-in advisor only.
 */
final class YourPWR_Board_Hub
{
    private const A_MOVE = 'yourpwr_ct_move';
    private const A_STAGES = 'yourpwr_ct_stages';

    public static function register(): void
    {
        add_action('admin_post_' . self::A_MOVE, [self::class, 'handle_move']);
        add_action('admin_post_' . self::A_STAGES, [self::class, 'handle_stages']);
    }

    // ------------------------------------------------------------------
    // Doing the work (testable without a browser)
    // ------------------------------------------------------------------

    /** Puts one person in a stage. Returns false if the person or the stage is not this advisor's. */
    public static function apply_move(int $advisorId, int $contactId, string $stage): bool
    {
        return YourPWR_Contact_Repository::set_status($contactId, $advisorId, $stage);
    }

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    public static function handle_move(): void
    {
        check_admin_referer(self::A_MOVE);
        $advisorId = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $ok = self::apply_move(
            $advisorId,
            absint($post['contact_id'] ?? 0),
            sanitize_key((string) ($post['status'] ?? ''))
        );

        if (!empty($post['yourpwr_ajax'])) {
            wp_send_json(['ok' => $ok], $ok ? 200 : 400);
        }

        YourPWR_Contacts_Hub::flash($advisorId, $ok ? 'ok' : 'bad', $ok ? 'Moved.' : 'That person or stage could not be found.');
        wp_safe_redirect(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'board']));
        exit;
    }

    public static function handle_stages(): void
    {
        check_admin_referer(self::A_STAGES);
        $advisorId = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $message = YourPWR_Pipeline::save_from_post($advisorId, $post);

        YourPWR_Contacts_Hub::flash($advisorId, 'ok', $message);
        wp_safe_redirect(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'stages']));
        exit;
    }

    // ------------------------------------------------------------------
    // Screens
    // ------------------------------------------------------------------

    public static function board_view(int $advisorId): string
    {
        $board = YourPWR_Pipeline::board($advisorId);
        $total = 0;

        foreach ($board as $column) {
            $total += $column['count'];
        }

        $moveUrl = YourPWR_Advisor_Hub::post_url();
        $nonce = wp_create_nonce(self::A_MOVE);

        ob_start();
        ?>
        <div class="pwr-hub-card">
            <div class="pwr-hub-card-head">
                <h3>Pipeline <span class="pwr-hub-sub">(<?php echo number_format($total); ?>)</span></h3>
                <span>
                    <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'stages'])); ?>">Edit stages</a>
                    <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts')); ?>">See as a list</a>
                </span>
            </div>
            <?php if ($total === 0): ?>
                <div class="pwr-hub-empty"><p><strong>Nobody here yet</strong><br><span class="pwr-hub-sub">People appear on the board when they share their details on your card, or when you add them or import a file.</span></p></div>
            <?php else: ?>
                <p class="pwr-hub-sub">Drag a card to another column, or open <strong>Move</strong> on the card.</p>
                <div class="pwr-bd" data-url="<?php echo esc_url($moveUrl); ?>" data-nonce="<?php echo esc_attr($nonce); ?>" data-action="<?php echo esc_attr(self::A_MOVE); ?>">
                    <?php foreach ($board as $key => $column): ?>
                        <section class="pwr-bd-col" data-stage="<?php echo esc_attr((string) $key); ?>" aria-label="<?php echo esc_attr($column['label']); ?>">
                            <h4><?php echo esc_html($column['label']); ?> <span class="pwr-bd-n" data-n><?php echo (int) $column['count']; ?></span></h4>
                            <?php foreach ($column['rows'] as $row): ?>
                                <?php YourPWR_Output::html(self::card($advisorId, $row, $board)); ?>
                            <?php endforeach; ?>
                            <?php if ($column['count'] > count($column['rows'])): ?>
                                <p class="pwr-hub-sub"><a href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_status' => (string) $key])); ?>">See all <?php echo number_format((int) $column['count']); ?> in the list</a></p>
                            <?php endif; ?>
                        </section>
                    <?php endforeach; ?>
                </div>
                <?php YourPWR_Assets::print_script(self::script()); ?>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array{label: string, count: int, rows: list<array<string, mixed>>}> $board
     */
    private static function card(int $advisorId, array $row, array $board): string
    {
        $cid = (int) $row['id'];
        $url = YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'contact', 'cid' => (string) $cid]);
        $detail = trim(implode(' at ', array_filter([(string) $row['job_title'], (string) $row['company']])));
        $name = (string) $row['person_name'] !== '' ? (string) $row['person_name'] : 'No name';

        ob_start();
        ?>
        <article class="pwr-bd-card" draggable="true" data-id="<?php echo (int) $cid; ?>">
            <strong><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($name); ?></a></strong>
            <?php if ($detail !== ''): ?><span class="pwr-hub-sub"><?php echo esc_html($detail); ?></span><?php endif; ?>
            <details class="pwr-bd-move">
                <summary>Move</summary>
                <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::A_MOVE); ?>">
                    <input type="hidden" name="contact_id" value="<?php echo (int) $cid; ?>">
                    <?php wp_nonce_field(self::A_MOVE); ?>
                    <select name="status" aria-label="Move <?php echo esc_attr($name); ?> to">
                        <?php foreach ($board as $key => $column): ?><option value="<?php echo esc_attr((string) $key); ?>" <?php selected((string) $row['status'], (string) $key); ?>><?php echo esc_html($column['label']); ?></option><?php endforeach; ?>
                    </select>
                    <button type="submit" class="pwr-hub-btn">Move</button>
                </form>
            </details>
        </article>
        <?php

        return (string) ob_get_clean();
    }

    public static function stages_view(int $advisorId): string
    {
        $stages = YourPWR_Pipeline::stages($advisorId);
        $keys = array_keys($stages);
        $custom = count(array_filter($keys, static fn (string $k): bool => !YourPWR_Pipeline::is_built_in($k)));

        ob_start();
        ?>
        <div class="pwr-hub-card">
            <div class="pwr-hub-card-head">
                <h3>Your stages</h3>
                <span><a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'board'])); ?>">Back to the board</a></span>
            </div>
            <p class="pwr-hub-sub">Rename a stage, change the order, or add stages of your own. The first one is where new people start. Stages that are built in (New, Contacted, Booked, Client and Not now) can be renamed and moved but not taken away. If you take away one of your own, the people in it move to Contacted.</p>
            <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::A_STAGES); ?>">
                <?php wp_nonce_field(self::A_STAGES); ?>
                <ol class="pwr-bd-stages">
                    <?php foreach ($stages as $key => $label): ?>
                        <li>
                            <input type="text" name="labels[<?php echo esc_attr((string) $key); ?>]" value="<?php echo esc_attr($label); ?>" maxlength="<?php echo (int) YourPWR_Pipeline::LABEL_MAX; ?>" aria-label="Name of stage <?php echo esc_attr($label); ?>">
                            <button type="submit" name="move" value="<?php echo esc_attr($key . ':-1'); ?>" class="pwr-hub-btn pwr-hub-btn-ghost" aria-label="Move <?php echo esc_attr($label); ?> up">&uarr;</button>
                            <button type="submit" name="move" value="<?php echo esc_attr($key . ':1'); ?>" class="pwr-hub-btn pwr-hub-btn-ghost" aria-label="Move <?php echo esc_attr($label); ?> down">&darr;</button>
                            <?php if (!YourPWR_Pipeline::is_built_in((string) $key)): ?>
                                <button type="submit" name="remove" value="<?php echo esc_attr((string) $key); ?>" class="pwr-hub-btn pwr-hub-btn-ghost">Take away</button>
                            <?php else: ?>
                                <span class="pwr-hub-sub">Built in</span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($custom < YourPWR_Pipeline::CUSTOM_MAX): ?>
                    <p><?php YourPWR_Output::html(YourPWR_Contacts_Hub::label('Add a stage', 'pwr-new-stage')); ?><input type="text" id="pwr-new-stage" name="new_label" maxlength="<?php echo (int) YourPWR_Pipeline::LABEL_MAX; ?>" placeholder="For example: Waiting for a call back"></p>
                <?php endif; ?>
                <p>
                    <button type="submit" class="pwr-hub-btn">Save</button>
                    <button type="submit" name="reset" value="1" class="pwr-hub-btn pwr-hub-btn-ghost">Back to the starting stages</button>
                </p>
            </form>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /** The drag and drop. Without it the Move button on each card does the same job. */
    private static function script(): string
    {
        return "(function(){var b=document.querySelector('.pwr-bd');if(!b||!window.fetch||!window.FormData){return;}var drag=null;"
            . "b.addEventListener('dragstart',function(e){var c=e.target.closest('.pwr-bd-card');if(!c){return;}drag=c;e.dataTransfer.effectAllowed='move';try{e.dataTransfer.setData('text/plain',c.getAttribute('data-id'));}catch(x){}c.classList.add('is-drag');});"
            . "b.addEventListener('dragend',function(){if(drag){drag.classList.remove('is-drag');}drag=null;b.querySelectorAll('.pwr-bd-col').forEach(function(x){x.classList.remove('is-over');});});"
            . "b.querySelectorAll('.pwr-bd-col').forEach(function(col){"
            . "col.addEventListener('dragover',function(e){if(drag){e.preventDefault();col.classList.add('is-over');}});"
            . "col.addEventListener('dragleave',function(){col.classList.remove('is-over');});"
            . "col.addEventListener('drop',function(e){e.preventDefault();col.classList.remove('is-over');if(!drag){return;}var card=drag,from=card.closest('.pwr-bd-col');if(from===col){return;}"
            . "var f=new FormData();f.append('action',b.getAttribute('data-action'));f.append('_wpnonce',b.getAttribute('data-nonce'));f.append('contact_id',card.getAttribute('data-id'));f.append('status',col.getAttribute('data-stage'));f.append('yourpwr_ajax','1');"
            . "fetch(b.getAttribute('data-url'),{method:'POST',body:f,credentials:'same-origin'}).then(function(r){if(!r.ok){throw new Error('x');}"
            . "var h=col.querySelector('h4');h.parentNode.insertBefore(card,h.nextSibling);"
            . "[from,col].forEach(function(c){var n=c.querySelector('[data-n]');if(n){n.textContent=c.querySelectorAll('.pwr-bd-card').length;}});"
            . "var sel=card.querySelector('select');if(sel){sel.value=col.getAttribute('data-stage');}"
            . "}).catch(function(){window.location.reload();});});});})();";
    }

    }
