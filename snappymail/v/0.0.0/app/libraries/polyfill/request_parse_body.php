<?php
namespace
{
	if (!function_exists('request_parse_body')) {
		function request_parse_body(): array
		{
			$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

			if (str_starts_with($contentType, 'application/x-www-form-urlencoded')) {
				parse_str(file_get_contents('php://input'), $aResult);
				return [$aResult, []];
			}

			if (str_starts_with($contentType, 'multipart/form-data')) {
				/**
				 * Code taken from https://github.com/Kekos/multipart-form-data-parser
				 */
				$content_type_parts = explode(';', $contentType);
				$content_type_parts = array_map('trim', $content_type_parts);
				if (!isset($content_type_parts[1]) || !str_starts_with($content_type_parts[1], 'boundary=')) {
					throw new RuntimeException('Missing Content-Type boundary');
				}
				$boundary = trim(substr($content_type_parts[1], 9), '"');

				$form_fields_spec = [];
				$files_spec = [];
				$boundary_pattern = sprintf("/(\r\n)?--%s\s*?(\r\n)?/", preg_quote($boundary, '/'));
				$parts = preg_split($boundary_pattern, file_get_contents('php://input'));
				if (!is_array($parts)) {
					throw new RuntimeException("Split boundary failed for {$boundary_pattern}");
				}

				array_shift($parts);
				array_pop($parts);

				$files_flat = [];

				foreach ($parts as $part) {
					$part_message = explode("\r\n\r\n", $part, 2);

					if (count($part_message) < 2) {
						// Missing headers are not a fault according to RFC 2046,
						// but we can't process this part without it.
						continue;
					}

					[$headers, $body] = $part_message;
					unset($part_message);

					$raw_headers = explode("\r\n", $headers);
					$headers = [];
					foreach ($raw_headers as $raw_header_line) {
						$header = new \SnappyMail\request_parse_body\HeaderLine($raw_header_line);

						$name = strtolower($header->getName());
						$headers[$name] = $header;
					}

					$disposition = $headers['content-disposition'] ?? null;

					if ($disposition === null || $content_disposition->getValue() !== 'form-data') {
						continue;
					}

					if ($filename = $disposition->getKeyValue('filename')) {
						static $file_index = 0;

						$content_type = 'text/plain';
						if (isset($headers['content-type'])) {
							$content_type = $headers['content-type']->getValue();
						}

						$temp = new \SnappyMail\File\Temporary();
						$temp->putContents($body);
						$uploaded_file = [
							'name' => $filename,
							'type' => $content_type,
							'tmp_name' => $temp->filename(),
							'error' => UPLOAD_ERR_OK,
							'size' => strlen($body),
							'File' => $temp
						];

						$form_name = $disposition->getKeyValue('name');
						if (null === $form_name) {
							$form_name = $file_index++;
						}

						$object_id = spl_object_id($temp);
						$files_spec[] = sprintf('%s=%d', rawurlencode($form_name), $object_id);
						$files_flat[$object_id] = $uploaded_file;
					} else {
						$name = $disposition->getKeyValue('name');
						if (null === $name || '' === $name) {
							continue;
						}
						$form_fields_spec[] = sprintf(
							'%s=%s',
							rawurlencode($name),
							rawurlencode($body)
						);
					}
				}

				// Now build $_POST
				$form_fields_spec = implode('&', $form_fields_spec);
				parse_str($form_fields_spec, $form_fields);

				// Now build $_FILES
				$files_spec = implode('&', $files_spec);
				parse_str($files_spec, $files);
				array_walk_recursive($files, function (&$value): void {
					$value = $files_flat[$value];
				});

				return [$form_fields, $files];
			}

			return [[], []];
		}
	}
}

namespace SnappyMail\request_parse_body
{
	class HeaderLine
	{
		private string $name;
		private string $value;
		/** @var array<string, string> */
		private array $key_values = [];

		public function __construct(string $raw_header_line)
		{
			$header_line = \explode(':', $raw_header_line, 2);
			if (\count($header_line) !== 2) {
				throw new \RuntimeException("HTTP header field value missing: {$raw_header_line}");
			}

			[$name, $value] = $header_line;

			if (\trim($name) !== $name) {
				throw new \RuntimeException("'HTTP header field name must not end with whitespace: {$raw_header_line}");
			}
			$this->name = $name;

			$value = \explode(';', $value);
			$value = \array_map('trim', $value);

			$this->value = \current($value);

			foreach ($value as $raw_value_part) {
				$value_part = \explode('=', $raw_value_part, 2);

				if (\count($value_part) !== 2) {
					continue;
				}

				[$key, $key_value] = $value_part;

				$key = \strtolower(\trim($key));
				$this->key_values[$key] = \trim(\trim($key_value), '"\'');
			}
		}

		public function getName(): string
		{
			return $this->name;
		}

		public function getValue(): string
		{
			return $this->value;
		}

		public function getKeyValue(string $key): ?string
		{
			return $this->key_values[$key] ?? null;
		}
	}
}
