<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Narrows the sample list down to the requests worth looking at.
 *
 * The form submits over GET so a filtered view can be bookmarked and shared,
 * which is what people actually do when comparing two environments.
 */
final class SampleFilterForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'cache_lens_sample_filter';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $query = $this->getRequest()->query;

    $form['#method'] = 'get';
    $form['#token'] = FALSE;
    $form['#cache'] = ['max-age' => 0];
    $form['#after_build'] = ['::stripFormArtefacts'];
    $form['#attributes']['class'][] = 'cache-lens-filter';

    $form['path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Path contains'),
      '#default_value' => (string) $query->get('path', ''),
      '#size' => 30,
      '#placeholder' => '/node/42',
    ];

    $form['user'] = [
      '#type' => 'select',
      '#title' => $this->t('User'),
      '#options' => [
        '' => $this->t('Anyone'),
        'auth' => $this->t('Authenticated'),
        'anon' => $this->t('Anonymous'),
      ],
      '#default_value' => (string) $query->get('user', ''),
    ];

    $form['min_round_trips'] = [
      '#type' => 'number',
      '#title' => $this->t('At least this many round trips'),
      '#default_value' => (string) $query->get('min_round_trips', ''),
      '#min' => 0,
      '#step' => 1,
      '#size' => 8,
    ];

    $form['assets'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include CSS and JS files'),
      '#default_value' => (bool) $query->get('assets', FALSE),
      '#description' => $this->t('Aggregated assets are built by PHP the first time they are requested, so they are measured too. They are hidden by default because they bury the pages.'),
    ];

    $form['actions'] = [
      '#type' => 'actions',
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Filter'),
      ],
    ];

    return $form;
  }

  /**
   * Removes the hidden fields a GET form would otherwise put in the URL.
   *
   * @param array $element
   *   The built form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The form without its internal fields.
   */
  public function stripFormArtefacts(array $element, FormStateInterface $form_state): array {
    unset($element['form_build_id'], $element['form_token'], $element['form_id']);
    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // A GET form needs no submit handling: the browser puts the values in the
    // query string and the controller reads them from there.
  }

}
