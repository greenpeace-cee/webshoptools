<?php

namespace Civi\Webshoptools;

use Civi\Webshoptools\Test\WebshoptoolsTestCase;

/**
 * "Order exported" and "Order exported date" of completed webshop orders
 *
 * @group headless
 */
class OrderExportedTest extends WebshoptoolsTestCase {

  private const DATE = '2024-01-15 00:00:00';

  /**
   * Create values, updates, expected "order exported", expected date ('now'
   * for the time of the test)
   */
  public static function exportedProvider(): array {
    $future = date('Y-m-d H:i:s', strtotime('+1 week'));
    return [
      // create
      'scheduled' => [['status_id' => 'Scheduled'], [], FALSE, NULL],
      'completed' => [['status_id' => 'Completed'], [], TRUE, 'now'],
      'default status (completed)' => [[], [], TRUE, 'now'],
      // core sets "Completed" for any activity date (CRM_Activity_BAO_Activity::create())
      'default status, date in the future' => [['activity_date_time' => $future], [], TRUE, 'now'],
      'completed, not exported' => [['status_id' => 'Completed', 'order_exported' => 0], [], TRUE, 'now'],
      'completed, not exported, with date' => [
        ['status_id' => 'Completed', 'order_exported' => 0, 'order_exported_date' => self::DATE], [], TRUE, 'now',
      ],
      'completed, exported' => [['status_id' => 'Completed', 'order_exported' => 1], [], TRUE, 'now'],
      'completed, exported, empty date' => [
        ['status_id' => 'Completed', 'order_exported' => 1, 'order_exported_date' => ''], [], TRUE, 'now',
      ],
      'completed, exported, with date' => [
        ['status_id' => 'Completed', 'order_exported' => 1, 'order_exported_date' => self::DATE], [], TRUE, self::DATE,
      ],
      'completed, with date' => [['status_id' => 'Completed', 'order_exported_date' => self::DATE], [], TRUE, self::DATE],
      'scheduled, exported' => [['status_id' => 'Scheduled', 'order_exported' => 1], [], TRUE, 'now'],
      'scheduled, exported, with date' => [
        ['status_id' => 'Scheduled', 'order_exported' => 1, 'order_exported_date' => self::DATE], [], TRUE, self::DATE,
      ],
      // update
      'scheduled → completed' => [['status_id' => 'Scheduled'], [['status_id' => 'Completed']], TRUE, 'now'],
      'scheduled with date → completed' => [
        ['status_id' => 'Scheduled', 'order_exported_date' => self::DATE], [['status_id' => 'Completed']], TRUE, self::DATE,
      ],
      'scheduled → completed, not exported, with date' => [
        ['status_id' => 'Scheduled'],
        [['status_id' => 'Completed', 'order_exported' => 0, 'order_exported_date' => self::DATE]],
        TRUE,
        'now',
      ],
      // the stored date is replaced
      'scheduled with date → completed, exported' => [
        ['status_id' => 'Scheduled', 'order_exported_date' => self::DATE],
        [['status_id' => 'Completed', 'order_exported' => 1]],
        TRUE,
        'now',
      ],
      'scheduled → completed, exported, with date' => [
        ['status_id' => 'Scheduled'],
        [['status_id' => 'Completed', 'order_exported' => 1, 'order_exported_date' => self::DATE]],
        TRUE,
        self::DATE,
      ],
      'completed → completed again' => [
        ['status_id' => 'Completed'],
        [['order_exported' => 0, 'order_exported_date' => ''], ['status_id' => 'Completed']],
        FALSE,
        NULL,
      ],
      'completed → scheduled' => [['status_id' => 'Completed'], [['status_id' => 'Scheduled']], TRUE, 'now'],
      'scheduled, set exported' => [['status_id' => 'Scheduled'], [['order_exported' => 1]], TRUE, 'now'],
      'scheduled, set exported again' => [
        ['status_id' => 'Scheduled', 'order_exported' => 1, 'order_exported_date' => self::DATE],
        [['order_exported' => 1]],
        TRUE,
        self::DATE,
      ],
      'cancelled' => [['status_id' => 'Scheduled'], [['status_id' => 'Cancelled']], FALSE, NULL],
    ];
  }

  /**
   * @dataProvider exportedProvider
   */
  public function testApi3(array $create, array $updates, ?bool $exported, ?string $date): void {
    $since = time();
    $id = $this->createOrderApi3($create);
    foreach ($updates as $update) {
      $this->updateOrderApi3($id, $update);
    }
    $this->assertExported($id, $exported, $date, $since);
  }

  /**
   * @dataProvider exportedProvider
   */
  public function testApi4(array $create, array $updates, ?bool $exported, ?string $date): void {
    $since = time();
    $id = $this->createOrderApi4($create);
    foreach ($updates as $update) {
      $this->updateOrderApi4($id, $update);
    }
    $this->assertExported($id, $exported, $date, $since);
  }

  /**
   * An order that was exported without a date keeps it empty on other changes
   */
  public function testExportedWithoutDateUnchanged(): void {
    $id = $this->createOrderApi3(['status_id' => 'Scheduled', 'order_type' => 1]);
    \CRM_Core_DAO::executeQuery(
      "UPDATE `{$this->getCustomTable()}` SET order_exported = 1 WHERE entity_id = %1",
      [1 => [$id, 'Positive']]
    );
    $this->updateOrderApi3($id, ['order_count' => 2]);
    $order = $this->getOrder($id);
    $this->assertTrue($order['order_exported']);
    $this->assertNull($order['order_exported_date']);
  }

  /**
   * Orders in the trash are handled too, e.g. when they are restored
   */
  public function testRestoreDeletedOrder(): void {
    $since = time();
    $id = $this->createOrderApi3(['status_id' => 'Scheduled', 'order_type' => 1, 'order_count' => 2]);
    $this->updateOrderApi3($id, ['is_deleted' => 1]);
    $this->updateOrderApi3($id, ['is_deleted' => 0, 'status_id' => 'Completed']);
    $order = $this->getOrder($id);
    $this->assertSame(self::ORDER_TYPE_1 . ' 2x', $order['subject']);
    $this->assertTrue($order['order_exported']);
    $this->assertDateIsRecent($order['order_exported_date'], $since);
  }

  /**
   * Orders created without a status are completed, so they are marked as
   * exported (see the "default status" rows)
   */
  public function testDefaultStatus(): void {
    $future = date('Y-m-d H:i:s', strtotime('+1 week'));
    foreach ([[], ['activity_date_time' => $future]] as $values) {
      $this->assertSame('Completed', $this->getOrder($this->createOrderApi3($values))['status']);
      $this->assertSame('Completed', $this->getOrder($this->createOrderApi4($values))['status']);
    }
  }

  private function assertExported(int $id, ?bool $exported, ?string $date, int $since): void {
    $order = $this->getOrder($id);
    $this->assertSame($exported, $order['order_exported'], 'order_exported');
    if ($date === 'now') {
      $this->assertDateIsRecent($order['order_exported_date'], $since);
    }
    else {
      $this->assertSame($date, $order['order_exported_date'], 'order_exported_date');
    }
  }

}
