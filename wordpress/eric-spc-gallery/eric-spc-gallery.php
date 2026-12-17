<?php
/**
 * Plugin Name: ERIC SPC Project Gallery
 * Description: Shows European Rotaract projects from Rotary's Service Project Center. Refreshes the local copy once a day from the GitHub snapshot.
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

const ERIC_SPC_SOURCE = 'https://raw.githubusercontent.com/Rotaract-Europe/rotaracteurope-website/main/src/data/spc-projects.json';
const ERIC_SPC_CRON = 'eric_spc_refresh_gallery';

add_action('init', 'eric_spc_schedule');
add_action(ERIC_SPC_CRON, 'eric_spc_refresh');
add_shortcode('eric_spc_gallery', 'eric_spc_render');
register_activation_hook(__FILE__, 'eric_spc_activate');

function eric_spc_schedule() {
    if (!wp_next_scheduled(ERIC_SPC_CRON)) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', ERIC_SPC_CRON);
    }
}

function eric_spc_activate() {
    eric_spc_schedule();
    eric_spc_refresh();
}

function eric_spc_cache_path() {
    $dir = wp_upload_dir();
    return trailingslashit($dir['basedir']) . 'eric-spc-projects.json';
}

function eric_spc_refresh() {
    if (get_transient('eric_spc_refreshing')) {
        return false;
    }
    set_transient('eric_spc_refreshing', 1, 5 * MINUTE_IN_SECONDS);

    $response = wp_remote_get(ERIC_SPC_SOURCE, array(
        'timeout' => 30,
        'headers' => array('Accept' => 'application/json'),
    ));

    if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
        delete_transient('eric_spc_refreshing');
        return false;
    }

    $body = wp_remote_retrieve_body($response);
    $data = json_decode($body, true);
    if (!is_array($data) || empty($data['projects']) || !is_array($data['projects'])) {
        delete_transient('eric_spc_refreshing');
        return false;
    }

    $path = eric_spc_cache_path();
    wp_mkdir_p(dirname($path));
    file_put_contents($path, $body);
    delete_transient('eric_spc_refreshing');
    return true;
}

function eric_spc_load() {
    $path = eric_spc_cache_path();
    $stale = !file_exists($path);
    if (!$stale) {
        $existing = json_decode(file_get_contents($path), true);
        $fetched = is_array($existing) && !empty($existing['fetchedAt']) ? strtotime($existing['fetchedAt']) : 0;
        $stale = !$fetched || (time() - $fetched) > DAY_IN_SECONDS;
    }
    if ($stale) {
        eric_spc_refresh();
    }
    if (!file_exists($path)) {
        return null;
    }
    $data = json_decode(file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function eric_spc_country_label($country) {
    if (in_array($country, array('England', 'Scotland', 'Wales', 'Northern Ireland'), true)) {
        return $country . ' (UK)';
    }
    if ($country === 'Czech Republic') {
        return 'Czechia';
    }
    return $country;
}

function eric_spc_date($iso) {
    if (!$iso) {
        return '';
    }
    $time = strtotime($iso);
    if (!$time) {
        return '';
    }
    return date_i18n('j M Y', $time);
}

function eric_spc_render() {
    $data = eric_spc_load();
    if (!$data) {
        return '<p>The project list is being downloaded from Rotary\'s Service Project Center. Reload this page in a minute.</p>';
    }

    $projects = $data['projects'];
    $counts = array();
    foreach ($projects as $project) {
        $country = isset($project['country']) ? $project['country'] : 'Unknown';
        if (!isset($counts[$country])) {
            $counts[$country] = 0;
        }
        $counts[$country]++;
    }
    uksort($counts, function ($a, $b) {
        return strcasecmp(eric_spc_country_label($a), eric_spc_country_label($b));
    });

    $fetched = !empty($data['fetchedAt']) ? gmdate('j M Y, H:i', strtotime($data['fetchedAt'])) : '';
    $count = count($projects);

    ob_start();
    ?>
    <div class="eric-spc">
      <p class="eric-spc__intro">
        <?php echo esc_html(number_format_i18n($count)); ?> projects with a Rotaract club as partner, from European countries in Rotary's
        <a href="https://spc.rotary.org/serviceinitiatives">Service Project Center</a>.
        Clubs publish these listings themselves. This page mirrors them and refreshes once a day.
      </p>
      <p class="eric-spc__add">
        <a class="eric-spc__button" href="https://spc.rotary.org/addProject">Add your project</a>
      </p>
      <?php if ($fetched) : ?>
        <p class="eric-spc__meta">Snapshot from <?php echo esc_html($fetched); ?> UTC.</p>
      <?php endif; ?>
      <div class="eric-spc__filters">
        <label for="eric-spc-country">Country</label>
        <select id="eric-spc-country">
          <option value="">All countries (<?php echo esc_html(number_format_i18n($count)); ?>)</option>
          <?php foreach ($counts as $country => $n) : ?>
            <option value="<?php echo esc_attr($country); ?>"><?php echo esc_html(eric_spc_country_label($country) . ' (' . number_format_i18n($n) . ')'); ?></option>
          <?php endforeach; ?>
        </select>
        <p class="eric-spc__count" data-eric-spc-count>Showing <?php echo esc_html(number_format_i18n($count)); ?> projects</p>
      </div>
      <div class="eric-spc__grid" data-eric-spc-grid>
        <?php foreach ($projects as $project) :
            $country = isset($project['country']) ? $project['country'] : '';
            $place = array_filter(array(
                isset($project['city']) ? $project['city'] : '',
                $country ? eric_spc_country_label($country) : '',
            ));
            $when = eric_spc_date(!empty($project['startDate']) ? $project['startDate'] : (!empty($project['endDate']) ? $project['endDate'] : ''));
            $summary = isset($project['summary']) ? $project['summary'] : '';
            if (strlen($summary) > 160) {
                $summary = rtrim(substr($summary, 0, 157)) . '…';
            }
            ?>
          <article class="eric-spc__card" data-country="<?php echo esc_attr($country); ?>">
            <?php if (!empty($project['imageUrl'])) : ?>
              <img class="eric-spc__image" src="<?php echo esc_url($project['imageUrl']); ?>" alt="" loading="lazy" width="640" height="360">
            <?php else : ?>
              <div class="eric-spc__image eric-spc__image--empty" aria-hidden="true"></div>
            <?php endif; ?>
            <div class="eric-spc__body">
              <p class="eric-spc__place"><?php echo esc_html(implode(' · ', $place)); ?><?php echo $when ? ' · ' . esc_html($when) : ''; ?></p>
              <h3><?php echo esc_html($project['title']); ?></h3>
              <?php if ($summary) : ?><p><?php echo esc_html($summary); ?></p><?php endif; ?>
              <?php if (!empty($project['spcUrl'])) : ?>
                <a href="<?php echo esc_url($project['spcUrl']); ?>" target="_blank" rel="noopener noreferrer">Open on Service Project Center</a>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </div>
    <style>
      .eric-spc { font-family: "Open Sans", Arial, sans-serif; color: #1c191b; }
      .eric-spc__intro { max-width: 72ch; }
      .eric-spc__button { display: inline-block; background: #d41367; color: #fff !important; font-weight: 700; text-decoration: none; padding: 12px 18px; }
      .eric-spc__button:hover { background: #9d0e4c; }
      .eric-spc__meta { color: #5f5860; font-size: 14px; }
      .eric-spc__filters { display: flex; flex-wrap: wrap; gap: 12px 16px; align-items: center; margin: 0 0 20px; padding: 14px 0; border-top: 1px solid #eadfe3; border-bottom: 1px solid #eadfe3; }
      .eric-spc__filters label { font-size: 13px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; }
      .eric-spc__filters select { font: inherit; padding: 8px 10px; border: 1px solid #eadfe3; background: #fff; min-width: min(280px, 100%); }
      .eric-spc__count { margin: 0; color: #5f5860; }
      .eric-spc__grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
      .eric-spc__card { border: 1px solid #eadfe3; background: #fff; display: flex; flex-direction: column; overflow: hidden; }
      .eric-spc__image { width: 100%; aspect-ratio: 16 / 10; object-fit: cover; background: #fbf7f8; }
      .eric-spc__image--empty { background: #f4e8ec; }
      .eric-spc__body { padding: 14px 16px 16px; display: flex; flex-direction: column; gap: 8px; flex: 1; }
      .eric-spc__body h3 { margin: 0; font-size: 20px; line-height: 1.25; }
      .eric-spc__body p { margin: 0; font-size: 14px; color: #5f5860; }
      .eric-spc__place { color: #d41367 !important; font-size: 12px !important; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; }
      .eric-spc__body a { margin-top: auto; color: #9d0e4c; font-weight: 700; text-decoration: none; }
      @media (max-width: 800px) { .eric-spc__grid { grid-template-columns: 1fr; } }
    </style>
    <script>
      (function () {
        var select = document.getElementById("eric-spc-country");
        var grid = document.querySelector("[data-eric-spc-grid]");
        var countEl = document.querySelector("[data-eric-spc-count]");
        if (!select || !grid || !countEl) return;
        var cards = grid.children;
        select.addEventListener("change", function () {
          var value = select.value;
          var visible = 0;
          for (var i = 0; i < cards.length; i++) {
            var show = !value || cards[i].getAttribute("data-country") === value;
            cards[i].hidden = !show;
            if (show) visible++;
          }
          countEl.textContent = "Showing " + visible + (visible === 1 ? " project" : " projects");
        });
      })();
    </script>
    <?php
    return ob_get_clean();
}
