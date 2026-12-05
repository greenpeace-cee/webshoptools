<?php

namespace Civi\Webshoptools;

use Civi\Api4\OptionValue;
use CRM_Webshoptools_ExtensionUtil as E;

/**
 * Checks a webshop order as it will be saved
 */
class WebshopOrderValidator {

  /**
   * Fields that can't change once an order is exported (forms only)
   */
  private const LOCKED_FIELDS = ['order_type', 'shirt_type', 'shirt_size', 'order_count'];

  /**
   * Errors by field: custom fields by name, plus "status_id" and
   * "target_contact_id"
   *
   * @param \Civi\Webshoptools\WebshopOrder $order
   * @param bool $isForm
   *   whether the order comes from a form; some rules only apply there
   */
  public static function validate(WebshopOrder $order, bool $isForm): array {
    $errors = [];
    $completedId = WebshopOrder::getCompletedStatusId();
    $isCompleted = $order->getStatusId() === $completedId;
    $isExported = !empty($order->get('order_exported'));
    $exportDate = $order->get('order_exported_date');

    if ($isCompleted && !$isExported) {
      $errors['order_exported'] = E::ts('A completed order must be marked as exported.');
    }
    $wasExported = !empty($order->getStored('order_exported')) && $order->getStoredStatusId() === $completedId;
    if ($wasExported && !$isCompleted) {
      $errors['status_id'] = E::ts("An exported order can't be reopened.");
    }
    elseif ($isExported && !$isCompleted) {
      $errors['status_id'] = E::ts('An exported order must be completed.');
    }
    if (!$isExported && !empty($exportDate)) {
      $errors['order_exported_date'] = E::ts('Only an exported order can have an export date.');
    }
    elseif ($isExported && empty($exportDate)) {
      $errors['order_exported_date'] = E::ts('An exported order needs an export date.');
    }
    elseif (!empty($exportDate) && self::toTimestamp($exportDate) > time()) {
      $errors['order_exported_date'] = E::ts("The export date can't be in the future.");
    }

    if (empty($order->get('order_type'))) {
      $errors['order_type'] = E::ts('The order type is required.');
    }
    $count = $order->get('order_count');
    if (!is_numeric($count) || (int) $count < 1) {
      $errors['order_count'] = E::ts('The number of items must be at least 1.');
    }
    $shirtType = $order->get('shirt_type');
    $shirtSize = $order->get('shirt_size');
    if (empty($shirtType) && !empty($shirtSize)) {
      $errors['shirt_type'] = E::ts('A shirt size needs a shirt type.');
    }
    elseif (!empty($shirtType) && empty($shirtSize)) {
      $errors['shirt_size'] = E::ts('A shirt type needs a shirt size.');
    }
    foreach (['order_type', 'shirt_type', 'shirt_size'] as $field) {
      $value = $order->get($field);
      if (!isset($errors[$field]) && self::isChanged($order, $field) && !empty($value) && !self::isActiveOption($field, $value)) {
        $errors[$field] = E::ts('"%1" is not an available option.', [1 => $value]);
      }
    }

    if (!empty($order->get('free_order'))) {
      if (!empty($order->get('payment_received'))) {
        $errors['payment_received'] = E::ts("A free order can't have a received payment.");
      }
      if (!empty($order->get('linked_contribution'))) {
        $errors['linked_contribution'] = E::ts("A free order can't have a linked contribution.");
      }
    }
    if (!isset($errors['payment_received']) && !empty($order->get('payment_received'))
      && empty($order->get('linked_membership')) && empty($order->get('linked_contribution'))) {
      $errors['payment_received'] = E::ts('A received payment needs a linked membership or contribution.');
    }

    $targetCount = $order->getTargetCount();
    if ($order->isOnePerContact() ? $targetCount === 0 : $targetCount !== 1) {
      $errors['target_contact_id'] = E::ts('An order needs exactly one contact.');
    }

    if ($isForm && !empty($order->getStored('order_exported'))) {
      foreach (self::LOCKED_FIELDS as $field) {
        if (!isset($errors[$field]) && self::isChanged($order, $field)) {
          $errors[$field] = E::ts("An exported order can't be changed.");
        }
      }
    }
    return $errors;
  }

  private static function isChanged(WebshopOrder $order, string $field): bool {
    return $order->isGiven($field) && (string) $order->get($field) !== (string) $order->getStored($field);
  }

  private static function isActiveOption(string $field, $value): bool {
    $optionGroupId = \CRM_Core_BAO_CustomField::getFieldByName("webshop_information.$field")['option_group_id'];
    return OptionValue::get(FALSE)
      ->addWhere('option_group_id', '=', $optionGroupId)
      ->addWhere('value', '=', $value)
      ->addWhere('is_active', '=', TRUE)
      ->execute()
      ->count() > 0;
  }

  /**
   * Timestamp of a date as the API ("2024-01-15 10:00:00") or core's formatting
   * ("20240115100000") gives it
   */
  private static function toTimestamp(string $date): int {
    if (preg_match('/^\d{14}$/', $date)) {
      return (int) \DateTime::createFromFormat('YmdHis', $date)->getTimestamp();
    }
    return (int) strtotime($date);
  }

}
