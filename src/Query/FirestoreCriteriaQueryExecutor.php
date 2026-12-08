<?php

namespace Schorts\FirestoreDAO\Query;

use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\Query;
use Schorts\SharedKernel\Criteria\Criteria;
use Schorts\SharedKernel\Criteria\Operator;
use Schorts\SharedKernel\Logger\Logger;
use Schorts\SharedKernel\UnitOfWork\UnitOfWork;
use Schorts\FirestoreDAO\Translators\CriteriaToFirestoreSymbolsTranslator;
use Schorts\FirestoreDAO\Query\QueryResult;
use Schorts\FirestoreDAO\UnitOfWork\FirestoreTransactionUnitOfWork;
use Location\Coordinate;
use Location\Distance\Vincenty;

final class FirestoreCriteriaQueryExecutor
{
  public static function execute(
    CollectionReference $collection,
    Criteria $criteria,
    ?UnitOfWork $uow = null,
    ?Logger $logger = null
  ): QueryResult {
    $geoFilter = null;

    foreach ($criteria->filters() as $f) {
      if ($f->operator === Operator::GEO_RADIUS) {
        $geoFilter = $f;

        break;
      }
    }

    $logger?->debug('[FirestoreCriteriaQueryExecutor execute] started', [
        'geoFilter' => $geoFilter,
        'criteria' => $criteria,
        'collection' => $collection->name(),
        'uow' => $uow,
      ],
    );

    if ($geoFilter) {
      $geoField = $geoFilter->field;
      $center = $geoFilter->value['center'];
      $radiusInM = $geoFilter->value['radiusInM'];
      $query = $collection;

      foreach ($criteria->filters() as $filter) {
        if ($filter->field === $geoField) continue;

        $query = $query->where(
          CriteriaToFirestoreSymbolsTranslator::translateField($filter->field),
          CriteriaToFirestoreSymbolsTranslator::translateOperator($filter->operator),
          CriteriaToFirestoreSymbolsTranslator::translateValue($filter->value)
        );
      }

      foreach ($criteria->orders() as $order) {
        $direction = CriteriaToFirestoreSymbolsTranslator::translateOrderDirection($order->direction);
        $query = $direction
          ? $query->orderBy($order->field, $direction)
          : $query->orderBy($order->field);
      }

      if ($criteria->limit()) {
        $query = $query->limit($criteria->limit());
      }

      $snapshot = ($uow instanceof FirestoreTransactionUnitOfWork) ? $uow->getQuery($query) : $query->documents();
      $filteredDocs = [];
      $distanceCalc = new Vincenty();

      foreach ($snapshot as $doc) {
        $data = $doc->data();

        if (!isset($data[$geoField])) continue;

        $coords = $data[$geoField];
        $coord = new Coordinate($coords['latitude'], $coords['longitude']);
        $centerCoord = new Coordinate($center[0], $center[1]);
        $distanceInM = $distanceCalc->getDistance($centerCoord, $coord);

        if ($distanceInM <= $radiusInM) {
          $filteredDocs[] = $doc;
        }
      }

      return new QueryResult($filteredDocs);
    }

    $query = self::buildQuery($collection, $criteria);
    $snapshot = ($uow instanceof FirestoreTransactionUnitOfWork) ? $uow->getQuery($query) : $query->documents();

    return new QueryResult(is_array($snapshot) ? $snapshot : iterator_to_array($snapshot));
  }

  /**
   * Counts the documents matching the criteria through Firestore's `count()`
   * aggregation instead of fetching them. Only the filters go into the
   * aggregation query: orders don't change the count, and limit/offset are
   * applied to the total arithmetically (the aggregation can't express the
   * skip-then-cap window). Callers must not use this when a GEO_RADIUS
   * filter is present — that filter is applied in PHP after fetching.
   */
  public static function count(CollectionReference $collection, Criteria $criteria): int
  {
    $total = self::buildQuery($collection, $criteria, true)->count();
    $remaining = max(0, $total - ($criteria->offset() ?? 0));
    $limit = $criteria->limit();

    return $limit === null ? $remaining : min($limit, $remaining);
  }

  private static function buildQuery(CollectionReference $collection, Criteria $criteria, bool $forCount = false): Query
  {
    $query = $collection;

    foreach ($criteria->filters() as $filter) {
      $query = $query->where(
        CriteriaToFirestoreSymbolsTranslator::translateField($filter->field),
        CriteriaToFirestoreSymbolsTranslator::translateOperator($filter->operator),
        CriteriaToFirestoreSymbolsTranslator::translateValue($filter->value)
      );
    }

    if ($forCount) {
      return $query;
    }

    foreach ($criteria->orders() as $order) {
      $direction = CriteriaToFirestoreSymbolsTranslator::translateOrderDirection($order->direction);
      $query = $direction
        ? $query->orderBy($order->field, $direction)
        : $query->orderBy($order->field);
    }

    if ($criteria->limit()) {
      $query = $query->limit($criteria->limit());
    }

    if ($criteria->offset() !== null && $criteria->offset() > 0) {
      $query = $query->offset($criteria->offset());
    }

    return $query;
  }
}
