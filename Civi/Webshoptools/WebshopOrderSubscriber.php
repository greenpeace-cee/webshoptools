<?php

namespace Civi\Webshoptools;

use Civi\Core\Attribute\CiviEventListener;
use Civi\Core\Event\GenericHookEvent;
use Civi\Core\Event\PreEvent;

/**
 * Fills in and validates "Webshop Order" activities
 */
class WebshopOrderSubscriber {

  /**
   * Activity forms whose webshop orders are validated
   */
  private const FORMS = ['CRM_Activity_Form_Activity', 'CRM_Fastactivity_Form_Add'];

  /**
   * Runs after other extensions' hook_civicrm_pre implementations (priority
   * -100), so validation sees the values that are saved
   */
  #[CiviEventListener(event: 'hook_civicrm_pre', priority: -110)]
  public function onPre(PreEvent $event): void {
    if ($event->entity !== 'Activity' || !in_array($event->action, ['create', 'edit'], TRUE)) {
      return;
    }
    $order = WebshopOrder::fromPreEvent($event);
    if (!$order) {
      return;
    }
    $order->fill();
    foreach ($order->getFilled() as $field => $value) {
      $event->setValue("webshop_information.$field", $value);
    }
    $event->params['subject'] = $order->getSubject();

    $errors = WebshopOrderValidator::validate($order, FALSE);
    if (!$errors) {
      return;
    }
    $message = 'Webshop order ' . ($order->getId() ?? '(new)') . ': ' . implode(' ', $errors);
    if (\Civi::settings()->get('webshoptools_validation') === 'enforce') {
      throw new \CRM_Core_Exception($message, 'webshoptools_validation', ['validation' => $errors]);
    }
    \Civi::log()->warning($message, ['webshoptools_errors' => $errors]);
  }

  #[CiviEventListener(event: 'hook_civicrm_validateForm')]
  public function onValidateForm(GenericHookEvent $event): void {
    if (!in_array($event->formName, self::FORMS, TRUE)) {
      return;
    }
    $form = $event->form;
    // the core form is also used by search tasks (BASIC, ADVANCED, ...) and for copies
    if ($form->getVar('_action') & (\CRM_Core_Action::VIEW | \CRM_Core_Action::DELETE | \CRM_Core_Action::RENEW)) {
      return;
    }
    $activityId = $form->getVar('_activityId');
    $order = WebshopOrder::fromForm($event->fields, $activityId ? (int) $activityId : NULL, $form->getVar('_activityTypeId'));
    if (!$order) {
      return;
    }
    $order->fill();
    foreach (WebshopOrderValidator::validate($order, TRUE) as $field => $message) {
      $element = in_array($field, ['status_id', 'target_contact_id'], TRUE)
        ? $field
        : WebshopOrder::getFormElementName($event->fields, $field);
      $event->errors[$element] = $message;
    }
  }

}
