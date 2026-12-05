<?php

namespace Civi\Webshoptools\Test;

use Psr\Log\AbstractLogger;

/**
 * Captures messages sent to Civi::log() while active
 */
class LogCapture extends AbstractLogger {

  /**
   * @var array
   */
  public $records = [];

  /**
   * @var array
   */
  private $originalChannels = [];

  public static function start(): self {
    $capture = new self();
    $manager = \Civi::container()->get('psr_log_manager');
    $capture->originalChannels = \Closure::bind(function () {
      return $this->channels;
    }, $manager, get_class($manager))();
    \Closure::bind(function ($logger) {
      $this->channels = ['default' => $logger];
    }, $manager, get_class($manager))($capture);
    return $capture;
  }

  public function stop(): void {
    $manager = \Civi::container()->get('psr_log_manager');
    $original = $this->originalChannels;
    \Closure::bind(function () use ($original) {
      $this->channels = $original;
    }, $manager, get_class($manager))();
  }

  public function log($level, $message, array $context = []): void {
    $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
  }

  /**
   * Messages logged with the given level
   */
  public function getMessages(string $level): array {
    return array_column(array_filter($this->records, function ($record) use ($level) {
      return $record['level'] === $level;
    }), 'message');
  }

}
