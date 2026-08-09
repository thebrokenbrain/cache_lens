<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\cache_lens\Storage\SampleStorageFactory;

/**
 * Discards every stored sample.
 *
 * The storage is resolved here rather than injected because discarding has to
 * reach every storage this site could be using, not only the one the current
 * process would have selected.
 */
final class ClearSamplesForm extends ConfirmFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'cache_lens_clear_samples';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Discard all stored Cache Lens samples?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('Samples are diagnostic only and are discarded on their own, but capturing a fresh set from a known starting point is usually clearer.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return $this->destination();
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Every storage this site could be using. With the default 'auto' setting
    // the web server and the command line can each have written to a different
    // one, and clearing only the current process's storage reported success
    // while leaving samples behind.
    foreach (SampleStorageFactory::createAll() as $storage) {
      if ($storage->isAvailable()) {
        $storage->clear();
      }
    }

    $this->messenger()->addStatus($this->t('Stored samples discarded.'));
    $form_state->setRedirectUrl($this->destination());
  }

  /**
   * Picks a landing page the current user is actually allowed to open.
   *
   * Discarding samples needs "administer cache lens" while the report needs
   * "view cache lens reports", and neither permission implies the other. Both
   * cancelling and confirming used to send an administrator who holds only the
   * first one to a page that answered 403, leaving them unable to tell whether
   * the samples had been discarded.
   *
   * @return \Drupal\Core\Url
   *   The report when it can be reached, the module status page otherwise.
   */
  private function destination(): Url {
    return $this->currentUser()->hasPermission('view cache lens reports')
      ? Url::fromRoute('cache_lens.report')
      : Url::fromRoute('cache_lens.settings');
  }

}
