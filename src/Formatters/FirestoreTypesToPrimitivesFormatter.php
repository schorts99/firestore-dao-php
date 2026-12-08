<?php

namespace Schorts\FirestoreDAO\Formatters;

use Google\Cloud\Core\Timestamp;

class FirestoreTypesToPrimitivesFormatter
{
  public static function format(array $data): array
  {
    return self::formatTimestamps($data);
  }

  private static function formatTimestamps(array $data): array
  {
    $formatted = $data;

    foreach ($formatted as $key => $value) {
      if ($value instanceof Timestamp) {
        // Microseconds (`u`), not ATOM: Firestore Timestamps carry
        // sub-second precision and truncating it here corrupts the value
        // when an entity is written back through the DAO.
        $formatted[$key] = $value->get()->format('Y-m-d\TH:i:s.uP');
      }
    }

    return $formatted;
  }
}
