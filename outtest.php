<?php
  header('Content-Type: application/json');
  $out = [];
  foreach (['http://apple.com', 'https://apple.com', 'https://api.groq.com/openai/v1/models'] as $u) {
      $t = microtime(true);
      $ch = curl_init($u);
      curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 8]);
      $body = curl_exec($ch);
      $out[$u] = [
          'errno' => curl_errno($ch),
          'error' => curl_error($ch),
          'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
          'ms' => round((microtime(true) - $t) * 1000),
      ];
      curl_close($ch);
  }
  echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
  echo "++++/n";
  phpinfo();