<?php

use Civi\Api4\CustomField;

/**
 * Collection of upgrade steps.
 */
class CRM_Webshoptools_Upgrader extends CRM_Extension_Upgrader_Base {

  /**
   * Fields that reference other entities, with their entity and table
   */
  private const LINKED_FIELDS = [
    'linked_membership' => ['Membership', 'civicrm_membership'],
    'linked_contribution' => ['Contribution', 'civicrm_contribution'],
  ];

  /**
   * Add foreign keys to "Linked Membership" and "Linked Contribution".
   *
   * The managed entities turned them into entity references, but core only
   * adds the foreign key to a column without an index. References to records
   * that don't exist are removed (and logged).
   */
  public function upgrade_2000(): bool {
    foreach (array_keys(self::LINKED_FIELDS) as $name) {
      self::addForeignKey($name);
    }
    return TRUE;
  }

  /**
   * Make the field an entity reference with a foreign key, like a new install
   */
  public static function addForeignKey(string $name): void {
    [$entity, $fkTable] = self::LINKED_FIELDS[$name];
    $field = CustomField::get(FALSE)
      ->addSelect('id', 'column_name', 'custom_group_id.table_name')
      ->addWhere('custom_group_id.name', '=', 'webshop_information')
      ->addWhere('name', '=', $name)
      ->execute()
      ->single();
    $table = $field['custom_group_id.table_name'];
    $column = $field['column_name'];
    $fkName = 'FK_' . CRM_Core_BAO_SchemaHandler::getIndexName($table, $column);
    if (CRM_Core_BAO_SchemaHandler::checkFKExists($table, $fkName)) {
      return;
    }

    $orphans = CRM_Core_DAO::executeQuery(
      "SELECT t.entity_id, t.`$column` AS value FROM `$table` t
        LEFT JOIN `$fkTable` fk ON fk.id = t.`$column`
        WHERE t.`$column` IS NOT NULL AND fk.id IS NULL
        ORDER BY t.entity_id"
    );
    while ($orphans->fetch()) {
      Civi::log()->warning("webshoptools: removed $name {$orphans->value} from activity {$orphans->entity_id}: no $entity with that ID");
      CRM_Core_DAO::executeQuery(
        "UPDATE `$table` SET `$column` = NULL WHERE entity_id = %1",
        [1 => [$orphans->entity_id, 'Positive']]
      );
    }

    // core doesn't add the foreign key while the column has an index
    $indexes = CRM_Core_DAO::executeQuery("SHOW INDEX FROM `$table` WHERE Column_name = %1", [1 => [$column, 'String']]);
    while ($indexes->fetch()) {
      CRM_Core_BAO_SchemaHandler::dropIndexIfExists($table, $indexes->Key_name);
    }
    CustomField::update(FALSE)
      ->addWhere('id', '=', $field['id'])
      ->addValue('data_type', 'EntityReference')
      ->addValue('html_type', 'Autocomplete-Select')
      ->addValue('fk_entity', $entity)
      ->execute();
    if (!CRM_Core_BAO_SchemaHandler::checkFKExists($table, $fkName)) {
      throw new CRM_Core_Exception("Could not add the foreign key $fkName to $table");
    }
  }

}
