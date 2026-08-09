<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\cache_lens\Sampler\SamplingState;
use Drupal\cache_lens\Storage\SampleStorageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the running configuration and the one action worth having in the UI.
 *
 * There is nothing to edit here on purpose. The kill switch lives in
 * settings.php so it can be thrown while the site is down and cannot be
 * flipped by anyone who reaches the admin interface.
 */
final class SettingsForm extends FormBase {

  /**
   * Constructs a SettingsForm.
   *
   * @param \Drupal\cache_lens\Storage\SampleStorageInterface $storage
   *   Where samples are kept.
   */
  public function __construct(private readonly SampleStorageInterface $storage) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('cache_lens.storage'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'cache_lens_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $settings = (array) Settings::get('cache_lens', []);
    $enabled = !empty($settings['enabled']);
    $sampling = SamplingState::fromSettings($settings);

    $form['#attached']['library'][] = 'cache_lens/report';

    // Settings that are on but select nothing are their own state, and the
    // loud one: the symptom is a report that stays empty for no visible
    // reason, so the page that exists to explain the module's state has to say
    // it rather than round the rate up to "every request".
    $severity = match (TRUE) {
      !$enabled => 'info',
      $sampling->isMisconfigured() => 'warning',
      default => 'ok',
    };

    $form['status'] = [
      '#type' => 'inline_template',
      '#template' => <<<'TWIG'
        <div class="cache-lens-finding cache-lens-finding--{{ severity }}">
          <div class="cache-lens-finding__head">
            <span class="cache-lens-badge cache-lens-badge--{{ severity }}">{{ label }}</span>
            <h3>{{ title }}</h3>
          </div>
          <p>{{ summary }}</p>
        </div>
      TWIG,
      '#context' => [
        'severity' => $severity,
        'label' => match ($severity) {
          'ok' => $this->t('Active'),
          'warning' => $this->t('Nothing is measured'),
          default => $this->t('Inert'),
        },
        'title' => $enabled ? $this->t('Sampling is on') : $this->t('Sampling is off'),
        'summary' => $enabled
          ? $sampling->describe()
          : $this->t('No cache bin is wrapped and the site behaves as if the module were uninstalled. The configuration audit still works.'),
      ],
    ];

    $rate = $enabled ? $sampling->label() : '—';
    $redacting = !isset($settings['redact']) || $settings['redact']
      ? $this->t('on')
      : $this->t('off');

    $rows = [
      [$this->t('Enabled'), $enabled ? $this->t('yes') : $this->t('no')],
      [$this->t('Sample rate'), $rate],
      [$this->t('Authenticated only'), empty($settings['only_authenticated']) ? $this->t('no') : $this->t('yes')],
      [$this->t('Path prefixes'), $this->formatList((array) ($settings['path_prefix'] ?? []))],
      [$this->t('Excluded paths'), $this->formatList((array) ($settings['exclude_paths'] ?? []))],
      [$this->t('On-demand token'), empty($settings['token']) ? $this->t('not set') : $this->t('set')],
      [$this->t('Command line'), empty($settings['cli']) ? $this->t('not sampled') : $this->t('sampled')],
      [$this->t('Cache ID redaction'), $redacting],
      [$this->t('Sample storage'), $this->storage->describe()],
      [$this->t('Storage available'), $this->storage->isAvailable() ? $this->t('yes') : $this->t('no')],
    ];

    $form['settings'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['cache-lens-table']],
      '#header' => [$this->t('Setting'), $this->t('Value')],
      '#rows' => $rows,
    ];

    // Both destinations are behind "view cache lens reports", which somebody
    // holding only "administer cache lens" does not have. A link element does
    // no access checking of its own, so without this the status page offered
    // an administrator two links that answered 403.
    $canRead = $this->currentUser()->hasPermission('view cache lens reports');

    $form['links'] = [
      '#theme' => 'item_list',
      '#access' => $canRead,
      '#items' => [
        [
          '#type' => 'link',
          '#title' => $this->t('Configuration audit'),
          '#url' => Url::fromRoute('cache_lens.audit'),
        ],
        [
          '#type' => 'link',
          '#title' => $this->t('Recent samples'),
          '#url' => Url::fromRoute('cache_lens.report'),
        ],
      ],
    ];

    $form['actions'] = [
      '#type' => 'actions',
      'clear' => [
        '#type' => 'link',
        '#title' => $this->t('Discard stored samples'),
        '#url' => Url::fromRoute('cache_lens.clear'),
        '#attributes' => ['class' => ['button']],
      ],
    ];

    return $form;
  }

  /**
   * Renders a settings list, or a dash when it is empty.
   *
   * @param array $values
   *   The configured values.
   *
   * @return string
   *   A comma separated list.
   */
  private function formatList(array $values): string {
    $values = array_filter(array_map('strval', $values));
    return $values === [] ? '—' : implode(', ', $values);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Nothing is editable here; the settings live in settings.php.
  }

}
