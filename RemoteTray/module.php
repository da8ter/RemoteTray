<?php

declare(strict_types=1);

class RemoteTray extends IPSModule
{
    private const IDENT_MONITOR_STATE = 'MonitorState';
    private const IDENT_REACHABLE     = 'Reachable';
    private const IDENT_LAST_UPDATE   = 'LastUpdate';
    private const TIMER_UPDATE        = 'UpdateTimer';

    // ═══════════════════════════════════════
    //  Lifecycle
    // ═══════════════════════════════════════

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 8765);
        $this->RegisterPropertyString('ApiKey', '');
        $this->RegisterPropertyInteger('UpdateInterval', 30);

        $this->RegisterTimer(self::TIMER_UPDATE, 0, 'RT_UpdateStatus($_IPS[\'TARGET\']);');
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);

        // Actions dynamisch setzen — umgeht form.json-Cache
        $id = $this->InstanceID;
        $form['actions'] = [
            [
                'type'    => 'Button',
                'caption' => 'Verbindung testen',
                'onClick' => "echo RT_TestConnection({$id});",
            ],
            [
                'type'    => 'Button',
                'caption' => 'Status aktualisieren',
                'onClick' => "RT_UpdateStatus({$id});",
            ],
        ];

        return json_encode($form);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        // Variablen registrieren
        $this->RegisterVariableBoolean(self::IDENT_MONITOR_STATE, $this->Translate('Monitor'), '~Switch', 0);
        $this->EnableAction(self::IDENT_MONITOR_STATE);

        $this->RegisterVariableBoolean(self::IDENT_REACHABLE, $this->Translate('Erreichbar'), '', 1);
        $this->RegisterVariableInteger(self::IDENT_LAST_UPDATE, $this->Translate('Letzte Aktualisierung'), '~UnixTimestamp', 2);

        // Konfiguration prüfen
        $host   = $this->ReadPropertyString('Host');
        $apiKey = $this->ReadPropertyString('ApiKey');

        if ($host === '' || $apiKey === '') {
            $this->SetStatus(200);
            $this->SetTimerInterval(self::TIMER_UPDATE, 0);
            return;
        }

        // Timer setzen (0 = deaktiviert)
        $interval = $this->ReadPropertyInteger('UpdateInterval');
        $this->SetTimerInterval(self::TIMER_UPDATE, $interval * 1000);

        $this->SetStatus(102);
        $this->UpdateStatus();
    }

    // ═══════════════════════════════════════
    //  RequestAction — UI-Toggle
    // ═══════════════════════════════════════

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case self::IDENT_MONITOR_STATE:
                if ($Value) {
                    $this->TurnOn();
                } else {
                    $this->TurnOff();
                }
                break;
        }
    }

    // ═══════════════════════════════════════
    //  Öffentliche Funktionen (Prefix RT_)
    // ═══════════════════════════════════════

    /**
     * Monitor einschalten.
     */
    public function TurnOn(): bool
    {
        $this->SendDebug(__FUNCTION__, 'TurnOn aufgerufen', 0);
        $result = $this->SendRequest('POST', '/screen/on');
        if ($result === false) {
            $this->SendDebug(__FUNCTION__, 'Request fehlgeschlagen', 0);
            return false;
        }

        $data = json_decode($result, true);
        $this->SendDebug(__FUNCTION__, 'Parsed: ' . print_r($data, true), 0);
        if (isset($data['success']) && $data['success'] === true) {
            $this->SetValue(self::IDENT_MONITOR_STATE, true);
            return true;
        }

        return false;
    }

    /**
     * Monitor ausschalten.
     */
    public function TurnOff(): bool
    {
        $this->SendDebug(__FUNCTION__, 'TurnOff aufgerufen', 0);
        $result = $this->SendRequest('POST', '/screen/off');
        if ($result === false) {
            $this->SendDebug(__FUNCTION__, 'Request fehlgeschlagen', 0);
            return false;
        }

        $data = json_decode($result, true);
        $this->SendDebug(__FUNCTION__, 'Parsed: ' . print_r($data, true), 0);
        if (isset($data['success']) && $data['success'] === true) {
            $this->SetValue(self::IDENT_MONITOR_STATE, false);
            return true;
        }

        return false;
    }

    /**
     * Status abfragen und Variablen aktualisieren.
     * Gibt den State-String zurück ("on", "off", "unknown" oder "" bei Fehler).
     */
    public function GetStatus(): string
    {
        $result = $this->SendRequest('GET', '/screen/status');
        if ($result === false) {
            $this->SetValue(self::IDENT_REACHABLE, false);
            $this->SetStatus(104);
            return '';
        }

        $data = json_decode($result, true);
        if (!is_array($data) || !isset($data['state'])) {
            $this->SetValue(self::IDENT_REACHABLE, false);
            $this->SetStatus(104);
            return '';
        }

        $this->SetValue(self::IDENT_MONITOR_STATE, $data['state'] === 'on');
        $this->SetValue(self::IDENT_REACHABLE, true);
        $this->SetValue(self::IDENT_LAST_UPDATE, time());
        $this->SetStatus(102);

        return $data['state'];
    }

    /**
     * Verbindung testen — gibt Erfolgsmeldung oder Fehler zurück.
     */
    public function TestConnection(): string
    {
        $state = $this->GetStatus();
        if ($state === '') {
            return 'Verbindung fehlgeschlagen! Prüfe Host, Port und API-Key.';
        }

        switch ($state) {
            case 'on':
                $stateText = 'AN';
                break;
            case 'off':
                $stateText = 'AUS';
                break;
            default:
                $stateText = 'Unbekannt';
                break;
        }

        return 'Verbindung erfolgreich! Monitor-Status: ' . $stateText;
    }

    /**
     * Timer-Callback / manueller Refresh.
     */
    public function UpdateStatus(): void
    {
        $this->GetStatus();
    }

    // ═══════════════════════════════════════
    //  HTTP-Hilfsfunktion
    // ═══════════════════════════════════════

    private function SendRequest(string $method, string $endpoint)
    {
        $host   = $this->ReadPropertyString('Host');
        $port   = $this->ReadPropertyInteger('Port');
        $apiKey = $this->ReadPropertyString('ApiKey');

        if ($host === '' || $apiKey === '') {
            $this->LogMessage('RemoteTray: Host oder ApiKey nicht konfiguriert', KL_WARNING);
            return false;
        }

        $url = 'http://' . $host . ':' . $port . $endpoint . '?key=' . urlencode($apiKey);

        $this->SendDebug(__FUNCTION__, $method . ' ' . $url, 0);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }

        $result   = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        $this->SendDebug(__FUNCTION__, 'HTTP ' . $httpCode . ' | Response: ' . ($result ?: '(leer)'), 0);

        if ($result === false || $error !== '') {
            $this->SendDebug(__FUNCTION__, 'cURL-Fehler: ' . $error, 0);
            $this->SetValue(self::IDENT_REACHABLE, false);
            $this->SetStatus(104);
            return false;
        }

        if ($httpCode >= 400) {
            $this->SendDebug(__FUNCTION__, 'HTTP-Fehler ' . $httpCode . ': ' . $result, 0);
            $this->SetValue(self::IDENT_REACHABLE, false);
            $this->SetStatus(104);
            return false;
        }

        return $result;
    }
}
