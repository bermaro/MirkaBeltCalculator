<?php

namespace MirkaBeltCalculator\Services;

use Plenty\Modules\Basket\Contracts\BasketItemRepositoryContract;
use MirkaBeltCalculator\Configs\PluginConfig;

/**
 * WarenkorbLeser (NEU v1.6.11, 22.12.2026)
 *
 * ZWECK:
 *   Liest die konfigurierten Baender DIREKT aus dem Warenkorb des Kunden -
 *   mit allen sechs Werten, Menge und Preis. Damit haengt die Zuordnung
 *   beim Bestellen nicht mehr allein am Sitzungs-Zettel.
 *
 * WO DIE WERTE LIEGEN (Beleg):
 *   Zu jedem Band legt Plenty sechs Unterzeilen im Warenkorb an
 *   (itemType 15). Jede Unterzeile zeigt mit "itemBundleRowId" auf ihr Band
 *   und traegt in "basketItemOrderParams" genau EINEN Kundenwert.
 *   - Plentys eigener Shop-Code (plugin-io, BasketService,
 *     filterVariationOrderProperties) liest sie genau so.
 *   - Beim Auftrag 332849 hat der Zahlungsanbieter Mollie die Werte auf
 *     diesem Weg bekommen (22994_239453 = Koernung 120).
 *
 * WARUM DAS BISHER NICHT GEFUNDEN WURDE:
 *   "basketItemOrderParams" wird von Plenty erst geladen, wenn man das Feld
 *   einmal anspricht. Ohne diesen Zugriff fehlt es in der Feldliste. Die
 *   Messung vom 08.09.2026 hat die Unterzeilen deshalb ohne Werte gesehen.
 *
 * WAS DIESE KLASSE NICHT TUT:
 *   Sie schreibt nichts. Sie wird NICHT in der Auftrags-Vorschau benutzt,
 *   sondern nur beim Zulegen, beim Entfernen und nach dem Bestellen.
 */
class WarenkorbLeser
{
    /** Warenkorb-Zeile, die nur eine Bestelleigenschaft traegt. */
    const TYP_EIGENSCHAFT = 15;

    /**
     * Liefert alle konfigurierten Baender aus dem Warenkorb.
     * Fehler werden NICHT abgefangen - das macht der Aufrufer.
     *
     * @param PluginConfig $config
     * @return array  Liste von [
     *     'basketItemId' => int, 'menge' => float, 'preis' => float,
     *     'werte' => [eigenschaftsId => Wert] ], sortiert nach basketItemId
     */
    public function leseBaender(PluginConfig $config)
    {
        /** @var BasketItemRepositoryContract $korb */
        $korb = pluginApp(BasketItemRepositoryContract::class);

        $baender     = [];   // basketItemId => Band
        $unterzeilen = [];   // basketItemId des Bandes => [propId => Wert]

        foreach ($korb->all() as $artikel) {
            $felder = $this->alsFelder($artikel);
            $id     = isset($felder['id']) ? (int) $felder['id'] : 0;
            $typ    = isset($felder['itemType']) ? (int) $felder['itemType'] : 0;
            if ($id <= 0) {
                continue;
            }

            // Unterzeile mit einem Kundenwert -> dem Band zuordnen.
            if ($typ === self::TYP_EIGENSCHAFT) {
                $bandId = isset($felder['itemBundleRowId']) ? (int) $felder['itemBundleRowId'] : 0;
                if ($bandId > 0) {
                    foreach ($this->werteAusFeldern($felder) as $propId => $wert) {
                        $unterzeilen[$bandId][$propId] = $wert;
                    }
                }
                continue;
            }

            $variationId = isset($felder['variationId']) ? (int) $felder['variationId'] : 0;
            if (!$config->isHandledVariation($variationId)) {
                continue; // Fremdartikel
            }

            // Werte, die (je nach Plenty-Stand) direkt am Band haengen ...
            $werte = $this->werteAusFeldern($felder);
            // ... und solche aus den mitgelieferten Unterzeilen.
            try {
                $kinder = $artikel->basketItemVariationProperties;
                if ($kinder !== null) {
                    foreach ($kinder as $kind) {
                        foreach ($this->werteAusFeldern($this->alsFelder($kind)) as $propId => $wert) {
                            $werte[$propId] = $wert;
                        }
                    }
                }
            } catch (\Throwable $egal) {
                // Nicht vorhanden -> die Unterzeilen aus all() genuegen.
            }

            // Der Konfigurator arbeitet mit givenPrice (Brutto je Pack).
            $preis = isset($felder['givenPrice']) ? (float) $felder['givenPrice'] : 0.0;
            if ($preis <= 0 && isset($felder['price'])) {
                $preis = (float) $felder['price'];
            }

            $baender[$id] = [
                'basketItemId' => $id,
                'menge'        => isset($felder['quantity']) ? (float) $felder['quantity'] : 0.0,
                'preis'        => $preis,
                'werte'        => $werte,
            ];
        }

        $ids = array_keys($baender);
        sort($ids);
        $ergebnis = [];
        foreach ($ids as $id) {
            $band = $baender[$id];
            if (isset($unterzeilen[$id])) {
                foreach ($unterzeilen[$id] as $propId => $wert) {
                    $band['werte'][$propId] = $wert;
                }
            }
            $ergebnis[] = $band;
        }
        return $ergebnis;
    }

    /**
     * Eine lesbare Zeile fuers Log: was liegt gerade im Warenkorb?
     *
     * @param PluginConfig $config
     * @param array        $baender  Ergebnis von leseBaender()
     * @return string
     */
    public function beschreibe(PluginConfig $config, $baender)
    {
        $teile = [];
        foreach ($baender as $band) {
            $w = $band['werte'];
            $teile[] = 'basketItemId=' . $band['basketItemId']
                . ', Menge=' . $band['menge']
                . ', Preis(brutto)=' . $band['preis']
                . ', Werte=' . $this->zaehleWerte($config, $w) . '/6'
                . ', Mirka-Nr=' . $this->wert($w, $config->getPropertyIdMirkaCode())
                . ', Qualitaet=' . $this->wert($w, $config->getPropertyIdSchleifmittel())
                . ', Koernung=' . $this->wert($w, $config->getPropertyIdKoernung())
                . ', Verbindung=' . $this->wert($w, $config->getPropertyIdVerbindung())
                . ', Breite=' . $this->wert($w, $config->getPropertyIdBreite())
                . ', Laenge=' . $this->wert($w, $config->getPropertyIdLaenge());
        }
        return 'Baender im Warenkorb=' . count($baender)
            . (count($teile) > 0 ? ' || ' . implode(' || ', $teile) : '');
    }

    /**
     * Wie viele der sechs Pflichtwerte sind vorhanden (0 bis 6)?
     */
    public function zaehleWerte(PluginConfig $config, $werte)
    {
        $ids = [
            $config->getPropertyIdSchleifmittel(),
            $config->getPropertyIdKoernung(),
            $config->getPropertyIdVerbindung(),
            $config->getPropertyIdBreite(),
            $config->getPropertyIdLaenge(),
            $config->getPropertyIdMirkaCode(),
        ];
        $n = 0;
        foreach ($ids as $id) {
            if ($this->wert($werte, $id) !== '') {
                $n++;
            }
        }
        return $n;
    }

    /** Ein Wert als Text ('' = nicht vorhanden). */
    private function wert($werte, $propId)
    {
        $propId = (int) $propId;
        return ($propId > 0 && isset($werte[$propId])) ? trim((string) $werte[$propId]) : '';
    }

    /**
     * Holt propertyId => value aus dem Feld basketItemOrderParams.
     */
    private function werteAusFeldern($felder)
    {
        $werte = [];
        if (!isset($felder['basketItemOrderParams']) || !is_array($felder['basketItemOrderParams'])) {
            return $werte;
        }
        foreach ($felder['basketItemOrderParams'] as $param) {
            if (!is_array($param) || !isset($param['propertyId']) || !isset($param['value'])) {
                continue;
            }
            if (is_array($param['value'])) {
                continue; // kein einfacher Text -> nichts raten
            }
            $wert = trim((string) $param['value']);
            if ((int) $param['propertyId'] > 0 && $wert !== '') {
                $werte[(int) $param['propertyId']] = $wert;
            }
        }
        return $werte;
    }

    /**
     * Wandelt eine Warenkorb-Zeile in ein Feld-Array um.
     * WICHTIG: Erst basketItemOrderParams ansprechen, damit Plenty die Werte
     * nachlaedt. Dann umwandeln und die Werte ausdruecklich mitnehmen.
     */
    private function alsFelder($zeile)
    {
        if (is_array($zeile)) {
            return $zeile;
        }
        if (!is_object($zeile)) {
            return [];
        }
        $params = null;
        try {
            $params = $zeile->basketItemOrderParams;
        } catch (\Throwable $egal) {
            $params = null;
        }
        $felder = $this->ueberJson($zeile);
        if ($params !== null) {
            $paramFelder = $this->ueberJson($params);
            if (count($paramFelder) > 0) {
                $felder['basketItemOrderParams'] = $paramFelder;
            }
        }
        return $felder;
    }

    /** Objekt/Liste -> Array ueber json (Sandbox-Regel: kein $obj->$name). */
    private function ueberJson($x)
    {
        $json = @json_encode($x);
        if (is_string($json) && $json !== '' && $json !== 'null') {
            $arr = @json_decode($json, true);
            if (is_array($arr)) {
                return $arr;
            }
        }
        return [];
    }
}
