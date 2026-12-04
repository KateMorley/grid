<?php

namespace KateMorley\Grid\Data;

/**
 * Reads battery storage data. The generation feed doesn't report battery
 * charging, so instead this sums the physical notifications of the balancing
 * mechanism units that are battery storage systems. Physical notifications are
 * what units expect to generate (positive) or consume (negative), rather than
 * metered values.
 */
class Battery {
  // Elexon's spreadsheet of fuel types for balancing mechanism units
  private const FUEL_TYPES_URL = 'https://www.elexon.co.uk/documents/data/operational-data/bmu-fuel-type/';

  // the list of battery units is cached, as the fuel types change infrequently
  private const CACHE_FILE     = 'grid-battery-units.json';
  private const CACHE_DURATION = 24 * 60 * 60;

  // names for units registered since the fuel types were last updated
  private const NAME_PATTERN = '/(?<![a-z])(bess|battery)(?![a-z])/i';

  /**
   * Returns the net battery storage output, in GW, for each five-minute period
   * in a time range, keyed by time. Negative values mean batteries are being
   * charged.
   *
   * @param int $start The start of the time range, as a Unix timestamp
   * @param int $end   The end of the time range, as a Unix timestamp
   *
   * @throws DataException If the data was invalid
   */
  public static function get(int $start, int $end): array {
    $start -= $start % (5 * 60);

    $rawData = @file_get_contents(
      sprintf(
        'https://data.elexon.co.uk/bmrs/api/v1/datasets/PN/stream?from=%s&to=%s&%s',
        gmdate('Y-m-d\\TH:i\\Z', $start),
        gmdate('Y-m-d\\TH:i\\Z', $end),
        implode('&', array_map(fn ($unit) => 'bmUnit=' . $unit, self::getUnits()))
      )
    );

    if ($rawData === false) {
      throw new DataException('Failed to read data');
    }

    $jsonData = json_decode($rawData, true);

    if (!is_array($jsonData)) {
      throw new DataException('Missing data');
    }

    // energy in MW-seconds for each five-minute period
    $energy = [];

    for ($time = $start; $time <= $end; $time += 5 * 60) {
      $energy[$time] = 0;
    }

    foreach ($jsonData as $item) {
      if (!is_array($item)) {
        throw new DataException('Invalid item');
      }

      self::addEnergy($energy, $item);
    }

    $data = [];

    foreach ($energy as $time => $value) {
      $data[gmdate('"Y-m-d H:i:s"', $time)] = round($value / 300 / 1000, 2);
    }

    return $data;
  }

  /**
   * Returns the names of the balancing mechanism units that are battery
   * storage systems, using a cached list if one was created recently.
   *
   * @throws DataException If the data was invalid
   */
  private static function getUnits(): array {
    $cacheFile = sys_get_temp_dir() . '/' . self::CACHE_FILE;

    if (
      is_file($cacheFile)
      && filemtime($cacheFile) > time() - self::CACHE_DURATION
    ) {
      $units = json_decode((string)@file_get_contents($cacheFile), true);

      if (is_array($units) && count($units) > 0) {
        return $units;
      }
    }

    $units = self::readUnits();

    @file_put_contents($cacheFile, json_encode($units), LOCK_EX);

    return $units;
  }

  /**
   * Reads the names of the balancing mechanism units that are battery storage
   * systems. Units are identified using the registered fuel type in Elexon's
   * fuel types spreadsheet, which is updated every few weeks. Units registered
   * since then are identified by having 'BESS' or 'battery' in their names.
   *
   * @throws DataException If the data was invalid
   */
  private static function readUnits(): array {
    [$fuelTypes, $batteries] = self::readFuelTypes();

    $rawData = @file_get_contents(
      'https://data.elexon.co.uk/bmrs/api/v1/reference/bmunits/all'
    );

    if ($rawData === false) {
      throw new DataException('Failed to read units');
    }

    $jsonData = json_decode($rawData, true);

    if (!is_array($jsonData)) {
      throw new DataException('Missing units');
    }

    $units = [];

    foreach ($jsonData as $unit) {
      if (!is_array($unit) || !is_string($unit['elexonBmUnit'] ?? null)) {
        continue;
      }

      $ids = array_filter(
        [$unit['elexonBmUnit'], $unit['nationalGridBmUnit'] ?? null],
        'is_string'
      );

      $isListed = false;
      $isBattery = false;

      foreach ($ids as $id) {
        $isListed  = $isListed || isset($fuelTypes[$id]);
        $isBattery = $isBattery || isset($batteries[$id]);
      }

      if (!$isListed) {
        $isBattery = (
          is_string($unit['bmUnitName'] ?? null)
          && preg_match(self::NAME_PATTERN, $unit['bmUnitName'])
        );
      }

      if ($isBattery) {
        $units[] = $unit['elexonBmUnit'];
      }
    }

    if (count($units) === 0) {
      throw new DataException('No battery units found');
    }

    return $units;
  }

  /**
   * Reads Elexon's fuel types spreadsheet, and returns sets of the identifiers
   * of all units it lists and of the battery units, as arrays keyed by
   * identifier. Units have two identifiers: the NESO identifier and the Elexon
   * settlement identifier.
   *
   * @return array{array<string,true>,array<string,true>} All and battery units
   *
   * @throws DataException If the data was invalid
   */
  private static function readFuelTypes(): array {
    $rawData = @file_get_contents(self::FUEL_TYPES_URL);

    if ($rawData === false) {
      throw new DataException('Failed to read fuel types');
    }

    $rows = self::readSpreadsheet($rawData);

    // find the columns using the header row
    $header  = array_shift($rows) ?? [];
    $columns = [];

    foreach (['NESO BMU ID', 'SETT UNIT ID', 'REG FUEL TYPE'] as $name) {
      $column = array_search($name, $header, true);

      if ($column === false) {
        throw new DataException('Missing fuel types column: ' . $name);
      }

      $columns[] = $column;
    }

    [$nesoColumn, $settlementColumn, $fuelTypeColumn] = $columns;

    $all       = [];
    $batteries = [];

    foreach ($rows as $row) {
      $ids = array_filter(
        [$row[$nesoColumn] ?? '', $row[$settlementColumn] ?? ''],
        fn ($id) => $id !== ''
      );

      foreach ($ids as $id) {
        $all[$id] = true;

        if (($row[$fuelTypeColumn] ?? '') === 'BATTERIES') {
          $batteries[$id] = true;
        }
      }
    }

    if (count($batteries) === 0) {
      throw new DataException('No battery fuel types found');
    }

    return [$all, $batteries];
  }

  /**
   * Returns the rows of the first worksheet in an Excel spreadsheet. Each row
   * is an array mapping column letters to cell values.
   *
   * @param string $data The spreadsheet data
   *
   * @throws DataException If the spreadsheet was invalid
   */
  private static function readSpreadsheet(string $data): array {
    $file = tempnam(sys_get_temp_dir(), 'grid');

    try {
      file_put_contents($file, $data);

      $zip = new \ZipArchive();

      if ($zip->open($file) !== true) {
        throw new DataException('Invalid spreadsheet');
      }

      $sharedStrings = $zip->getFromName('xl/sharedStrings.xml');
      $worksheet     = $zip->getFromName('xl/worksheets/sheet1.xml');

      $zip->close();
    } finally {
      unlink($file);
    }

    if ($worksheet === false) {
      throw new DataException('Missing worksheet');
    }

    // text is stored separately from the worksheet, and referenced by index
    $strings = [];

    if ($sharedStrings !== false) {
      $xml = @simplexml_load_string($sharedStrings);

      if ($xml === false) {
        throw new DataException('Invalid shared strings');
      }

      foreach ($xml->si as $item) {
        $strings[] = implode('', array_map('strval', $item->xpath('.//*[local-name()="t"]')));
      }
    }

    $xml = @simplexml_load_string($worksheet);

    if ($xml === false) {
      throw new DataException('Invalid worksheet');
    }

    $rows = [];

    foreach ($xml->sheetData->row as $row) {
      $values = [];

      foreach ($row->c as $cell) {
        $column = preg_replace('/\d+$/', '', (string)$cell['r']);

        $values[$column] = match ((string)$cell['t']) {
          's'         => $strings[(int)$cell->v] ?? '',
          'inlineStr' => (string)$cell->is->t,
          default     => (string)$cell->v
        };
      }

      $rows[] = $values;
    }

    return $rows;
  }

  /**
   * Adds the energy for a physical notification to the five-minute periods it
   * overlaps. Each notification is a straight line between two levels.
   *
   * @param array $energy The energy for each five-minute period
   * @param array $item   The physical notification
   *
   * @throws DataException If the notification was invalid
   */
  private static function addEnergy(array &$energy, array $item): void {
    foreach (['timeFrom', 'timeTo'] as $key) {
      if (!is_string($item[$key] ?? null)) {
        throw new DataException('Missing ' . $key);
      }
    }

    foreach (['levelFrom', 'levelTo'] as $key) {
      if (!is_int($item[$key] ?? null) && !is_float($item[$key] ?? null)) {
        throw new DataException('Invalid ' . $key);
      }
    }

    $from = strtotime($item['timeFrom']);
    $to   = strtotime($item['timeTo']);

    if ($from === false || $to === false || $to < $from) {
      throw new DataException(
        'Invalid times: ' . $item['timeFrom'] . ' to ' . $item['timeTo']
      );
    }

    if ($to === $from) {
      return;
    }

    $slope = ($item['levelTo'] - $item['levelFrom']) / ($to - $from);
    $level = fn ($time) => $item['levelFrom'] + $slope * ($time - $from);

    for (
      $period = $from - $from % (5 * 60);
      $period < $to;
      $period += 5 * 60
    ) {
      if (!isset($energy[$period])) {
        continue;
      }

      $start = max($from, $period);
      $end   = min($to, $period + 5 * 60);

      $energy[$period] += ($level($start) + $level($end)) / 2 * ($end - $start);
    }
  }
}
