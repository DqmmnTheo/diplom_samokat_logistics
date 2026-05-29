<?php

class RouteHelper {
    public static function distance($lat1, $lon1, $lat2, $lon2) {
        if ($lat1 === null || $lon1 === null || $lat2 === null || $lon2 === null) {
            return 0.0;
        }

        $lat1 = (float)$lat1;
        $lon1 = (float)$lon1;
        $lat2 = (float)$lat2;
        $lon2 = (float)$lon2;

        if ($lat1 == $lat2 && $lon1 == $lon2) {
            return 0.0;
        }

        $earthRadiusKm = 6371;
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);

        $a = sin($latDelta / 2) * sin($latDelta / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($lonDelta / 2) * sin($lonDelta / 2);
        $a = min(1.0, max(0.0, $a));

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public static function transportSpeedKmh($transportType) {
        $speeds = array(
            'пеший' => 4.5,
            'велосипед' => 14.0,
            'автомобиль' => 28.0,
        );

        return isset($speeds[$transportType]) ? $speeds[$transportType] : 10.0;
    }

    public static function maxStopsByTransport($transportType) {
        $limits = array(
            'пеший' => 2,
            'велосипед' => 4,
            'автомобиль' => 6,
        );

        return isset($limits[$transportType]) ? $limits[$transportType] : 3;
    }

    public static function estimateMinutes($distanceKm, $transportType, $stopsCount = 0) {
        $speed = max(1.0, self::transportSpeedKmh($transportType));
        $travelMinutes = ((float)$distanceKm / $speed) * 60;
        $serviceMinutes = max(0, (int)$stopsCount) * 4;

        return (int)ceil($travelMinutes + $serviceMinutes);
    }

    public static function deliveryDeadlineMinutesLeft($order) {
        if (!empty($order['delivery_deadline_at'])) {
            $deadline = strtotime($order['delivery_deadline_at']);
        } elseif (!empty($order['created_at'])) {
            $deadline = strtotime($order['created_at'] . ' +60 minutes');
        } else {
            return 60;
        }

        return (int)floor(($deadline - time()) / 60);
    }

    public static function formatOrderAddress($order) {
        $city = isset($order['city']) && $order['city'] ? $order['city'] : 'Ярославль';
        $street = isset($order['street']) ? $order['street'] : '';
        $house = isset($order['house']) ? $order['house'] : '';
        $address = 'г. ' . $city . ', ' . self::formatStreetName($street);

        if ($house !== '') {
            $address .= ', д. ' . $house;
        }
        if (!empty($order['building'])) {
            $address .= ', корп. ' . $order['building'];
        }
        if (!empty($order['entrance'])) {
            $address .= ', под. ' . $order['entrance'];
        }
        if (!empty($order['floor'])) {
            $address .= ', эт. ' . $order['floor'];
        }
        if (!empty($order['apartment'])) {
            $address .= ', кв. ' . $order['apartment'];
        }

        return $address;
    }

    public static function formatStreetName($street) {
        $street = trim((string)$street);
        if ($street === '') {
            return '';
        }

        $lowerStreet = function_exists('mb_strtolower') ? mb_strtolower($street, 'UTF-8') : strtolower($street);
        $hasStreetType = preg_match('/(проспект|пр-т|шоссе|площадь|бульвар|проезд|переулок|набережная|тракт|аллея)/u', $lowerStreet);

        return $hasStreetType ? $street : 'ул. ' . $street;
    }

    public static function routeDistance($orders, $startLat, $startLng, $finishLat = null, $finishLng = null) {
        $distance = 0.0;
        $currentLat = $startLat;
        $currentLng = $startLng;

        foreach ($orders as $order) {
            if (empty($order['lat']) || empty($order['lng'])) {
                continue;
            }

            $distance += self::distance($currentLat, $currentLng, $order['lat'], $order['lng']);
            $currentLat = $order['lat'];
            $currentLng = $order['lng'];
        }

        if ($finishLat !== null && $finishLng !== null && !empty($orders)) {
            $distance += self::distance($currentLat, $currentLng, $finishLat, $finishLng);
        }

        return round($distance, 2);
    }

    public static function optimizeOrderSequence($orders, $startLat, $startLng, $finishLat = null, $finishLng = null) {
        $ordersWithCoords = array();
        $ordersWithoutCoords = array();

        foreach ($orders as $order) {
            if (!empty($order['lat']) && !empty($order['lng'])) {
                $ordersWithCoords[] = $order;
            } else {
                $ordersWithoutCoords[] = $order;
            }
        }

        if (count($ordersWithCoords) <= 1) {
            return array_merge($ordersWithCoords, $ordersWithoutCoords);
        }

        $route = array();
        $remaining = $ordersWithCoords;
        $currentLat = $startLat;
        $currentLng = $startLng;

        while (!empty($remaining)) {
            $bestIndex = 0;
            $bestDistance = 1.0E+100;

            foreach ($remaining as $index => $order) {
                $distance = self::distance($currentLat, $currentLng, $order['lat'], $order['lng']);
                if ($distance < $bestDistance) {
                    $bestDistance = $distance;
                    $bestIndex = $index;
                }
            }

            $selected = $remaining[$bestIndex];
            $route[] = $selected;
            $currentLat = $selected['lat'];
            $currentLng = $selected['lng'];
            array_splice($remaining, $bestIndex, 1);
        }

        $route = self::improveRouteTwoOpt($route, $startLat, $startLng, $finishLat, $finishLng);

        return array_merge($route, $ordersWithoutCoords);
    }

    public static function buildDeliveryBatch(PDO $pdo, $courier, $options = array()) {
        $maxWeight = isset($courier['max_weight_kg']) ? (float)$courier['max_weight_kg'] : 10.0;
        $transportType = isset($courier['transport_type']) ? $courier['transport_type'] : 'велосипед';
        $maxStops = isset($options['max_stops'])
            ? (int)$options['max_stops']
            : self::maxStopsByTransport($transportType);

        $startLat = !empty($courier['lat']) ? (float)$courier['lat'] : (float)$courier['ds_lat'];
        $startLng = !empty($courier['lng']) ? (float)$courier['lng'] : (float)$courier['ds_lng'];
        $finishLat = isset($courier['ds_lat']) ? (float)$courier['ds_lat'] : null;
        $finishLng = isset($courier['ds_lng']) ? (float)$courier['ds_lng'] : null;

        $stmt = $pdo->prepare("
            SELECT o.*, cl.name AS client_name, cl.phone AS client_phone
            FROM orders o
            JOIN clients cl ON cl.id = o.client_id
            WHERE o.darkstore_id = ?
              AND o.status = 'новый'
              AND o.courier_id IS NULL
              AND o.total_weight <= ?
              AND o.lat IS NOT NULL
              AND o.lng IS NOT NULL
            ORDER BY o.created_at ASC, o.id ASC
            LIMIT 50
        ");
        $stmt->execute(array($courier['darkstore_id'], $maxWeight));
        $candidates = $stmt->fetchAll();

        if (empty($candidates)) {
            return array(
                'orders' => array(),
                'order_ids' => array(),
                'total_weight' => 0.0,
                'distance_km' => 0.0,
                'eta_minutes' => 0,
                'capacity_left' => $maxWeight,
            );
        }

        $bestBatch = null;
        $seedCandidates = array_slice($candidates, 0, 12);

        foreach ($seedCandidates as $seed) {
            $batch = array($seed);
            $totalWeight = (float)$seed['total_weight'];
            $remaining = array();

            foreach ($candidates as $candidate) {
                if ((int)$candidate['id'] !== (int)$seed['id']) {
                    $remaining[] = $candidate;
                }
            }

            while (count($batch) < $maxStops) {
                $bestCandidateIndex = null;
                $bestInsertPosition = null;
                $bestScore = 1.0E+100;

                foreach ($remaining as $index => $candidate) {
                    if ($totalWeight + (float)$candidate['total_weight'] > $maxWeight) {
                        continue;
                    }

                    $insertion = self::findBestInsertion($batch, $candidate, $startLat, $startLng, $finishLat, $finishLng);
                    $maxExtraDistance = self::maxExtraKmByTransport($transportType);
                    $extraMinutes = self::estimateMinutes($insertion['extra_km'], $transportType, 0);
                    $weightLoadRatio = ($totalWeight + (float)$candidate['total_weight']) / max(1.0, $maxWeight);
                    $deadlineLeft = self::deliveryDeadlineMinutesLeft($candidate);
                    $deadlinePenalty = $deadlineLeft < 20 ? (20 - $deadlineLeft) * 1.8 : 0;
                    $freshnessBonus = max(0, 90 - $deadlineLeft) * 0.08;
                    $score = ($extraMinutes * 1.7) + ($insertion['extra_km'] * 4) + ($weightLoadRatio * 2) + $deadlinePenalty - $freshnessBonus;

                    if ($insertion['extra_km'] <= $maxExtraDistance && $score < $bestScore) {
                        $bestCandidateIndex = $index;
                        $bestInsertPosition = $insertion['position'];
                        $bestScore = $score;
                    }
                }

                if ($bestCandidateIndex === null) {
                    break;
                }

                array_splice($batch, $bestInsertPosition, 0, array($remaining[$bestCandidateIndex]));
                $totalWeight += (float)$remaining[$bestCandidateIndex]['total_weight'];
                array_splice($remaining, $bestCandidateIndex, 1);
            }

            $batch = self::optimizeOrderSequence($batch, $startLat, $startLng, $finishLat, $finishLng);
            $distanceKm = self::routeDistance($batch, $startLat, $startLng, $finishLat, $finishLng);

            $candidateBatch = array(
                'orders' => $batch,
                'order_ids' => array_map(function($order) { return (int)$order['id']; }, $batch),
                'total_weight' => round($totalWeight, 2),
                'distance_km' => $distanceKm,
                'eta_minutes' => self::estimateMinutes($distanceKm, $transportType, count($batch)),
                'capacity_left' => round($maxWeight - $totalWeight, 2),
                'load_percent' => (int)round(($totalWeight / max(1.0, $maxWeight)) * 100),
            );

            if (
                $bestBatch === null
                || count($candidateBatch['orders']) > count($bestBatch['orders'])
                || (
                    count($candidateBatch['orders']) === count($bestBatch['orders'])
                    && $candidateBatch['eta_minutes'] < $bestBatch['eta_minutes']
                )
            ) {
                $bestBatch = $candidateBatch;
            }
        }

        return $bestBatch;
    }

    public static function getOnTheWayOrders($pdo, $darkstoreId, $mainOrderId, $divergenceFactor = 1.3) {
        $stmt = $pdo->prepare("SELECT lat, lng FROM darkstores WHERE id = ?");
        $stmt->execute(array($darkstoreId));
        $ds = $stmt->fetch();
        if (!$ds) return array();

        $stmt = $pdo->prepare("SELECT lat, lng FROM orders WHERE id = ?");
        $stmt->execute(array($mainOrderId));
        $main = $stmt->fetch();
        if (!$main) return array();

        $directDist = self::distance($ds['lat'], $ds['lng'], $main['lat'], $main['lng']);

        $stmt = $pdo->prepare("
            SELECT id, street, house, lat, lng, total_weight
            FROM orders
            WHERE darkstore_id = ? AND status = 'новый' AND courier_id IS NULL AND id != ?
        ");
        $stmt->execute(array($darkstoreId, $mainOrderId));
        $others = $stmt->fetchAll();

        $suggested = array();
        foreach ($others as $order) {
            if (empty($order['lat']) || empty($order['lng'])) continue;

            $distToOrder = self::distance($ds['lat'], $ds['lng'], $order['lat'], $order['lng']);
            $distFromOrderToMain = self::distance($order['lat'], $order['lng'], $main['lat'], $main['lng']);
            $totalPath = $distToOrder + $distFromOrderToMain;

            if ($totalPath <= $directDist * $divergenceFactor) {
                $order['extra_km'] = round($totalPath - $directDist, 2);
                $suggested[] = $order;
            }
        }

        usort($suggested, function($a, $b) {
            return $a['extra_km'] <=> $b['extra_km'];
        });

        return $suggested;
    }

    private static function maxExtraKmByTransport($transportType) {
        $limits = array(
            'пеший' => 0.8,
            'велосипед' => 1.8,
            'автомобиль' => 4.0,
        );

        return isset($limits[$transportType]) ? $limits[$transportType] : 1.5;
    }

    private static function findBestInsertion($route, $candidate, $startLat, $startLng, $finishLat = null, $finishLng = null) {
        $bestPosition = count($route);
        $bestDistance = 1.0E+100;
        $currentDistance = self::routeDistance($route, $startLat, $startLng, $finishLat, $finishLng);

        for ($position = 0; $position <= count($route); $position++) {
            $testRoute = $route;
            array_splice($testRoute, $position, 0, array($candidate));
            $distance = self::routeDistance($testRoute, $startLat, $startLng, $finishLat, $finishLng);

            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $bestPosition = $position;
            }
        }

        return array(
            'position' => $bestPosition,
            'extra_km' => round(max(0, $bestDistance - $currentDistance), 2),
        );
    }

    private static function improveRouteTwoOpt($route, $startLat, $startLng, $finishLat = null, $finishLng = null) {
        if (count($route) < 4) {
            return $route;
        }

        $improved = true;
        $iterations = 0;

        while ($improved && $iterations < 20) {
            $improved = false;
            $iterations++;

            for ($i = 0; $i < count($route) - 2; $i++) {
                for ($j = $i + 1; $j < count($route) - 1; $j++) {
                    $newRoute = $route;
                    $slice = array_reverse(array_slice($newRoute, $i, $j - $i + 1));
                    array_splice($newRoute, $i, $j - $i + 1, $slice);

                    if (
                        self::routeDistance($newRoute, $startLat, $startLng, $finishLat, $finishLng)
                        < self::routeDistance($route, $startLat, $startLng, $finishLat, $finishLng)
                    ) {
                        $route = $newRoute;
                        $improved = true;
                    }
                }
            }
        }

        return $route;
    }
}
