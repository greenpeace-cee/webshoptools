<?php

namespace Civi\Webshoptools;

use Civi\Api4\Activity;
use Civi\Api4\ActivityContact;
use Civi\Api4\OptionValue;
use Civi\Core\Event\PreEvent;

/**
 * A webshop order being saved: the given values, the stored ones, and the
 * values this extension fills in
 */
class WebshopOrder {

  /**
   * Custom fields of webshop orders, by name
   */
  public const FIELDS = [
    'order_type',
    'shirt_type',
    'shirt_size',
    'order_count',
    'order_exported',
    'order_exported_date',
    'payment_received',
    'free_order',
    'linked_contribution',
    'linked_membership',
  ];

  /**
   * Activity ID, NULL for a new order
   *
   * @var int|null
   */
  private $id;

  /**
   * Stored activity (type, status, webshop fields), NULL for a new order
   *
   * @var array|null
   */
  private $stored;

  /**
   * Whether each field was given, by field name
   *
   * @var bool[]
   */
  private $given = [];

  /**
   * Given values, by field name
   *
   * @var array
   */
  private $new = [];

  /**
   * Stored values (empty ones as NULL), by field name
   *
   * @var array
   */
  private $old = [];

  /**
   * Given status ID, if any
   *
   * @var int|null
   */
  private $statusId;

  /**
   * Given target contact IDs, NULL if not given
   *
   * @var int[]|null
   */
  private $targetIds;

  /**
   * Values filled in by fill(), by field name
   *
   * @var array
   */
  private $filled = [];

  /**
   * Whether a form creates one order per target contact
   *
   * @var bool
   */
  private $isOnePerContact = FALSE;

  /**
   * The order an activity save makes, NULL if it isn't a webshop order
   */
  public static function fromPreEvent(PreEvent $event): ?self {
    $values = [];
    foreach (self::FIELDS as $field) {
      // only values core saves: not API3's NULL custom_N keys, which never reach 'custom'
      $name = "webshop_information.$field";
      if (!empty($event->params['custom'][self::getFieldId($field)]) || array_key_exists($name, $event->params)) {
        $values[$field] = $event->getValue($name);
      }
    }
    return self::create(
      $event->action === 'edit' ? (int) $event->id : NULL,
      $event->getValue('activity_type_id'),
      $event->hasValue('status_id') ? $event->getValue('status_id') : NULL,
      $event->hasValue('target_contact_id') ? $event->getValue('target_contact_id') : NULL,
      $values
    );
  }

  /**
   * The order an activity form submits, NULL if it isn't a webshop order
   *
   * @param array $fields
   *   submitted values, with custom fields as custom_<field ID>_<row ID>
   * @param int|null $activityId
   *   NULL when adding an activity
   * @param int|string|null $activityTypeId
   *   the form's activity type, used if $fields has none
   */
  public static function fromForm(array $fields, ?int $activityId, $activityTypeId): ?self {
    $values = [];
    foreach (self::FIELDS as $field) {
      $key = self::findFormKey($fields, $field);
      if ($key !== NULL) {
        $values[$field] = self::formatFormValue($field, $fields[$key]);
      }
    }
    $order = self::create(
      $activityId,
      $fields['activity_type_id'] ?? $activityTypeId,
      $fields['status_id'] ?? NULL,
      $fields['target_contact_id'] ?? NULL,
      $values
    );
    if ($order && $order->isNew()) {
      // core form: "separation", fastactivity: "is_multi_activity"
      $order->isOnePerContact = ($fields['separation'] ?? NULL) === 'separate' || !empty($fields['is_multi_activity']);
    }
    return $order;
  }

  /**
   * Name of the form element of a field: the submitted one, or else one with
   * the row of the other submitted webshop fields
   */
  public static function getFormElementName(array $fields, string $field): string {
    $key = self::findFormKey($fields, $field);
    if ($key !== NULL) {
      return $key;
    }
    $row = '-1';
    foreach (self::FIELDS as $otherField) {
      $otherKey = self::findFormKey($fields, $otherField);
      if ($otherKey !== NULL) {
        $row = substr($otherKey, strrpos($otherKey, '_') + 1);
        break;
      }
    }
    return 'custom_' . self::getFieldId($field) . '_' . $row;
  }

  private static function create(?int $id, $typeId, $statusId, $targetIds, array $values): ?self {
    $orderTypeId = (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Webshop Order');
    if (!empty($typeId) && (int) $typeId !== $orderTypeId) {
      return NULL;
    }
    $stored = $id ? self::getStoredActivity($id) : NULL;
    if ((int) ($typeId ?: ($stored['activity_type_id'] ?? NULL)) !== $orderTypeId) {
      return NULL;
    }
    $order = new self();
    $order->id = $id;
    $order->stored = $stored;
    $order->statusId = ($statusId === NULL || $statusId === '') ? NULL : (int) $statusId;
    if ($targetIds !== NULL) {
      $targetIds = is_array($targetIds) ? $targetIds : explode(',', (string) $targetIds);
      $order->targetIds = array_map('intval', array_filter($targetIds));
    }
    foreach (self::FIELDS as $field) {
      $order->given[$field] = array_key_exists($field, $values);
      $order->new[$field] = $values[$field] ?? NULL;
      $order->old[$field] = empty($stored["webshop_information.$field"]) ? NULL : $stored["webshop_information.$field"];
    }
    return $order;
  }

  /**
   * Fill in the default count and the export fields. The subject comes from
   * getSubject().
   */
  public function fill(): void {
    $defaultCount = \CRM_Core_BAO_CustomField::getFieldByName('webshop_information.order_count')['default_value'] ?? '';
    if ($this->isNew() && ($this->new['order_count'] ?? '') === '' && $defaultCount !== '') {
      $this->setFilled('order_count', $defaultCount);
    }

    if ($this->isBeingCompleted()) {
      if ($this->needsExportDate()) {
        $this->setFilled('order_exported_date', \CRM_Utils_Date::currentDBDate());
      }
      $this->setFilled('order_exported', 1);
    }
    elseif ($this->given['order_exported'] && !empty($this->new['order_exported']) && empty($this->old['order_exported'])) {
      if (empty($this->get('order_exported_date'))) {
        $this->setFilled('order_exported_date', \CRM_Utils_Date::currentDBDate());
      }
    }
  }

  /**
   * Values filled in by fill(), by field name
   */
  public function getFilled(): array {
    return $this->filled;
  }

  public function isNew(): bool {
    return $this->id === NULL;
  }

  public function getId(): ?int {
    return $this->id;
  }

  /**
   * Value as it will be saved
   */
  public function get(string $field) {
    return $this->given[$field] ? $this->new[$field] : $this->old[$field];
  }

  /**
   * Stored value, NULL if empty
   */
  public function getStored(string $field) {
    return $this->old[$field];
  }

  public function isGiven(string $field): bool {
    return $this->given[$field];
  }

  /**
   * Status ID as it will be saved
   */
  public function getStatusId(): ?int {
    return $this->statusId ?? (isset($this->stored['status_id']) ? (int) $this->stored['status_id'] : NULL);
  }

  public function getStoredStatusId(): ?int {
    return isset($this->stored['status_id']) ? (int) $this->stored['status_id'] : NULL;
  }

  /**
   * Whether a form creates one order per target contact, so each order gets
   * one of them
   */
  public function isOnePerContact(): bool {
    return $this->isOnePerContact;
  }

  /**
   * Number of target contacts as they will be saved
   */
  public function getTargetCount(): int {
    if ($this->targetIds !== NULL || $this->isNew()) {
      return count($this->targetIds ?? []);
    }
    return ActivityContact::get(FALSE)
      ->addWhere('activity_id', '=', $this->id)
      ->addWhere('record_type_id:name', '=', 'Activity Targets')
      ->execute()
      ->countFetched();
  }

  /**
   * "<order type> <shirt type>/<shirt size> <count>x", leaving out empty parts
   */
  public function getSubject(): string {
    $labels = [];
    foreach (['order_type', 'shirt_type', 'shirt_size', 'order_count'] as $field) {
      $labels[$field] = self::getLabel($field, $this->get($field));
    }
    $shirt = $labels['shirt_type'] . ($labels['shirt_size'] === '' ? '' : '/' . $labels['shirt_size']);
    return implode(' ', array_filter([$labels['order_type'], $shirt, $labels['order_count'] . 'x'], 'strlen'));
  }

  public static function getCompletedStatusId(): int {
    return (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_status_id', 'Completed');
  }

  private function setFilled(string $field, $value): void {
    $this->filled[$field] = $value;
    $this->given[$field] = TRUE;
    $this->new[$field] = $value;
  }

  /**
   * Whether the order is created as completed or changes to completed
   */
  private function isBeingCompleted(): bool {
    $completedId = self::getCompletedStatusId();
    if ($this->statusId !== $completedId) {
      return FALSE;
    }
    return $this->isNew() || $this->getStoredStatusId() !== $completedId;
  }

  /**
   * Whether completing the order sets the export date
   */
  private function needsExportDate(): bool {
    if ($this->given['order_exported'] && $this->new['order_exported'] == '0' && $this->given['order_exported_date']) {
      return TRUE;
    }
    if ($this->given['order_exported'] && $this->new['order_exported'] == '1') {
      return !$this->given['order_exported_date'] || empty($this->new['order_exported_date']);
    }
    return empty($this->old['order_exported_date']) && empty($this->new['order_exported_date']);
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

  private static function getFieldId(string $field): int {
    return (int) \CRM_Core_BAO_CustomField::getFieldByName("webshop_information.$field")['id'];
  }

  private static function findFormKey(array $fields, string $field): ?string {
    $prefix = 'custom_' . self::getFieldId($field) . '_';
    foreach (array_keys($fields) as $key) {
      if (str_starts_with((string) $key, $prefix)) {
        return $key;
      }
    }
    return NULL;
  }

  /**
   * Submitted value in the form getValue() of the pre hook returns it
   */
  private static function formatFormValue(string $field, $value) {
    $dataType = \CRM_Core_BAO_CustomField::getFieldByName("webshop_information.$field")['data_type'] ?? NULL;
    if ($dataType === 'Boolean' && $value !== NULL && $value !== '') {
      return (bool) $value;
    }
    return $value;
  }

}
