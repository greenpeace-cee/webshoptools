<?php

namespace Civi\Webshoptools;

use Civi\Api4\Activity;
use Civi\Api4\OptionValue;
use Civi\Core\Attribute\CiviEventListener;
use Civi\Core\Event\PreEvent;

/**
 * Fills in the subject and the export fields of "Webshop Order" activities
 */
class OrderSubscriber {

  /**
   * Custom fields of webshop orders, by name
   */
  private const FIELDS = [
    'order_type',
    'shirt_type',
    'shirt_size',
    'order_count',
    'order_exported',
    'order_exported_date',
  ];

  #[CiviEventListener(event: 'hook_civicrm_pre')]
  public function onPre(PreEvent $event): void {
    if ($event->entity !== 'Activity' || !in_array($event->action, ['create', 'edit'], TRUE)) {
      return;
    }
    $typeId = $event->getValue('activity_type_id');
    if (!empty($typeId) && (int) $typeId !== self::getOrderTypeId()) {
      return;
    }
    $stored = $event->action === 'edit' ? self::getStoredActivity((int) $event->id) : NULL;
    if ((int) ($typeId ?: ($stored['activity_type_id'] ?? NULL)) !== self::getOrderTypeId()) {
      return;
    }

    $given = $new = $old = [];
    foreach (self::FIELDS as $field) {
      $given[$field] = $event->hasValue("webshop_information.$field");
      $new[$field] = $given[$field] ? $event->getValue("webshop_information.$field") : NULL;
      $old[$field] = empty($stored["webshop_information.$field"]) ? NULL : $stored["webshop_information.$field"];
    }

    $defaultCount = \CRM_Core_BAO_CustomField::getFieldByName('webshop_information.order_count')['default_value'] ?? '';
    if ($event->action === 'create' && !$given['order_count'] && $defaultCount !== '') {
      $event->setValue('webshop_information.order_count', $defaultCount);
      $given['order_count'] = TRUE;
      $new['order_count'] = $defaultCount;
    }

    $event->params['subject'] = self::getSubject($given, $new, $old);

    if (self::isCompleted($event, $stored)) {
      if (self::needsExportDate($given, $new, $old)) {
        $event->setValue('webshop_information.order_exported_date', \CRM_Utils_Date::currentDBDate());
      }
      $event->setValue('webshop_information.order_exported', 1);
    }
    elseif ($given['order_exported'] && !empty($new['order_exported']) && empty($old['order_exported'])) {
      $date = $given['order_exported_date'] ? $new['order_exported_date'] : $old['order_exported_date'];
      if (empty($date)) {
        $event->setValue('webshop_information.order_exported_date', \CRM_Utils_Date::currentDBDate());
      }
    }
  }

  /**
   * Type, status and webshop fields of an activity (also one in the trash: API4
   * doesn't filter by is_deleted when fetching by ID)
   */
  private static function getStoredActivity(int $id): ?array {
    return Activity::get(FALSE)
      ->addSelect('activity_type_id', 'status_id', 'webshop_information.*')
      ->addWhere('id', '=', $id)
      ->execute()
      ->first();
  }

  private static function getOrderTypeId(): int {
    return (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Webshop Order');
  }

  /**
   * Whether the order is created as completed or changes to completed
   */
  private static function isCompleted(PreEvent $event, ?array $stored): bool {
    $completedId = (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_status_id', 'Completed');
    $statusId = (int) $event->getValue('status_id');
    if ($stored === NULL) {
      return $statusId === $completedId;
    }
    return $statusId === $completedId && (int) $stored['status_id'] !== $completedId;
  }

  /**
   * Whether completing the order sets the export date
   */
  private static function needsExportDate(array $given, array $new, array $old): bool {
    if ($given['order_exported'] && $new['order_exported'] == '0' && $given['order_exported_date']) {
      return TRUE;
    }
    if ($given['order_exported'] && $new['order_exported'] == '1') {
      return !$given['order_exported_date'] || empty($new['order_exported_date']);
    }
    return empty($old['order_exported_date']) && empty($new['order_exported_date']);
  }

  /**
   * "<order type> <shirt type>/<shirt size> <count>x", with the given values or
   * else the stored ones, leaving out empty parts
   */
  private static function getSubject(array $given, array $new, array $old): string {
    $labels = [];
    foreach (['order_type', 'shirt_type', 'shirt_size', 'order_count'] as $field) {
      $labels[$field] = self::getLabel($field, $given[$field] ? $new[$field] : $old[$field]);
    }
    $shirt = $labels['shirt_type'] . ($labels['shirt_size'] === '' ? '' : '/' . $labels['shirt_size']);
    return implode(' ', array_filter([$labels['order_type'], $shirt, $labels['order_count'] . 'x'], 'strlen'));
  }

  /**
   * Label of an option value, or the value itself
   */
  private static function getLabel(string $field, $value): string {
    $optionGroupId = \CRM_Core_BAO_CustomField::getFieldByName("webshop_information.$field")['option_group_id'] ?? NULL;
    if (!$optionGroupId || empty($value)) {
      return (string) $value;
    }
    $option = OptionValue::get(FALSE)
      ->addSelect('label')
      ->addWhere('option_group_id', '=', $optionGroupId)
      ->addWhere('value', '=', $value)
      ->execute()
      ->first();
    return $option['label'] ?? (string) $value;
  }

}
