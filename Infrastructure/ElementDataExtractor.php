<?php

namespace BitrixCdd\Infrastructure;

use Bitrix\Main\Loader;
use Bitrix\Iblock\PropertyEnumerationTable;
use BitrixCdd\Services\IBlockConfigService;
use BitrixCdd\Services\Typographer;

/**
 * Извлечение и трансформация данных элементов инфоблока согласно конфигурации
 *
 * Читает описание доступных полей из конфигурации инфоблока и преобразует
 * данные элементов в формат, пригодный для использования в компонентах
 */
class ElementDataExtractor
{
    private IBlockConfigService $configService;
    private ?Typographer $typographer = null;
    private ?ImageProcessor $imageProcessor = null;

    public function __construct(IBlockConfigService $configService)
    {
        $this->configService = $configService;
    }

    private function getTypographer(): Typographer
    {
        if ($this->typographer === null) {
            $this->typographer = new Typographer();
        }
        return $this->typographer;
    }

    private function getImageProcessor(): ImageProcessor
    {
        if ($this->imageProcessor === null) {
            $this->imageProcessor = new ImageProcessor();
        }
        return $this->imageProcessor;
    }

    /**
     * Получить элементы инфоблока с трансформацией данных
     *
     * @param string $iblockCode Код инфоблока
     * @param array $filter Фильтр для GetList
     * @param array $params Параметры (limit, order и т.д.)
     * @return array Массив трансформированных элементов
     */
    public function getElements(string $iblockCode, array $filter = ['ACTIVE' => 'Y'], array $params = []): array
    {
        if (!Loader::includeModule('iblock')) {
            return [];
        }

        // Получаем менеджер инфоблока
        $manager = $this->configService->getManager($iblockCode);
        if (!$manager) {
            return [];
        }

        // Получаем конфигурацию инфоблока
        $config = $this->configService->getConfig($iblockCode);
        if (!$config || !isset($config['fields'])) {
            return [];
        }

        $fieldsConfig = $config['fields'];

        // Подготавливаем список полей для select
        $select = ['ID', 'CODE', 'NAME', 'SORT', 'ACTIVE'];

        // Добавляем только стандартные поля
        foreach ($fieldsConfig as $fieldName => $fieldConfig) {
            if ($fieldConfig['type'] === 'standard') {
                $select[] = $fieldName;
            }
        }

        $select[] = 'PROPERTY_*';

        // Получаем элементы через manager
        $elements = $manager->getElements(array_merge(
            ['filter' => $filter, 'select' => $select],
            $params
        ));

        // Собираем список полей с typograph
        $typographFields = $this->resolveTypographFields($config);

        // Трансформируем каждый элемент
        $result = [];
        foreach ($elements as $element) {
            $item = $this->transformElement($element, $fieldsConfig);
            if (!empty($typographFields)) {
                $item = $this->applyTypograph($item, $typographFields);
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Трансформировать один элемент согласно конфигурации полей
     *
     * @param array $element Данные элемента
     * @param array $fieldsConfig Конфигурация полей
     * @return array Трансформированные данные
     */
    private function transformElement(array $element, array $fieldsConfig): array
    {
        if (!isset($element['fields'])) {
            return [];
        }

        $fields = $element['fields'];
        $result = [];

        $elementId = isset($fields['ID']) ? (int)$fields['ID'] : 0;
        $iblockId = isset($fields['IBLOCK_ID']) ? (int)$fields['IBLOCK_ID'] : 0;

        foreach ($fieldsConfig as $fieldName => $fieldConfig) {
            $fieldType = $fieldConfig['type'] ?? null;

            if ($fieldType === 'standard') {
                $rawKey = '~' . $fieldName;
                $value = isset($fields[$rawKey]) ? $fields[$rawKey] : ($fields[$fieldName] ?? null);

                if (in_array($fieldName, ['PREVIEW_PICTURE', 'DETAIL_PICTURE']) && $value) {
                    $fileId = $value;
                    $value = \CFile::GetPath($fileId);

                    if (!empty($fieldConfig['resize'])) {
                        $result[$fieldName . '_ORIGINAL'] = $value;
                        $resized = $this->getImageProcessor()->resize($fileId, $fieldConfig['resize']);
                        if ($resized !== null) {
                            $value = $resized;
                        }
                    }
                }

                $result[$fieldName] = $value;
            } elseif ($fieldType === 'property') {
                $propertyType = $fieldConfig['property_type'] ?? 'string';
                $resize = ($propertyType === 'file' && !empty($fieldConfig['resize']))
                    ? $fieldConfig['resize']
                    : null;
                $value = $this->transformProperty(
                    $elementId,
                    $iblockId,
                    $fieldName,
                    $propertyType,
                    $resize
                );

                if ($resize !== null) {
                    // С resize файловое свойство возвращается парой: ресайз + оригинал
                    $result[$fieldName] = $value['VALUE'];
                    $result[$fieldName . '_ORIGINAL'] = $value['ORIGINAL'];
                } else {
                    $result[$fieldName] = $value;
                }
            }
        }

        if (!isset($result['ACTIVE'])) {
            $result['ACTIVE'] = $fields['ACTIVE'] ?? 'Y';
        }

        return $result;
    }

    /**
     * Преобразовать значение свойства согласно его типу
     *
     * @param int $elementId ID элемента
     * @param int $iblockId ID инфоблока
     * @param string $propertyCode Код свойства
     * @param string $propertyType Тип свойства (string, file, text, enum)
     * @param array|null $resize Параметры ресайза для file: ['width' => W, 'height' => H].
     *                           Если заданы, возвращается ['VALUE' => ресайз, 'ORIGINAL' => оригинал]
     * @return mixed Преобразованное значение
     */
    private function transformProperty(int $elementId, int $iblockId, string $propertyCode, string $propertyType, ?array $resize = null)
    {
        if ($resize !== null && $propertyType !== 'file') {
            $resize = null;
        }

        if (!$elementId || !$iblockId) {
            return $this->wrapResized($this->getEmptyValue($propertyType), $resize);
        }

        // CIBlockElement::GetProperty не имеет D7 аналога для получения свойств элемента
        $propRes = \CIBlockElement::GetProperty($iblockId, $elementId, [], ['CODE' => $propertyCode]);

        if (!$propRes) {
            return $this->wrapResized($this->getEmptyValue($propertyType), $resize);
        }

        $values = [];
        $enumValues = [];
        $isMultiple = false;

        while ($prop = $propRes->Fetch()) {
            if (!isset($isMultipleDefined)) {
                $isMultiple = ($prop['MULTIPLE'] === 'Y');
                $isMultipleDefined = true;
            }

            if ($prop['VALUE']) {
                $values[] = $prop['VALUE'];
                if ($propertyType === 'enum' && !empty($prop['VALUE_ENUM'])) {
                    $enumValues[] = $prop['VALUE_ENUM'];
                }
            }
        }

        if (empty($values)) {
            // Для одиночных файловых свойств возвращаем пустую строку, а не массив
            if (($propertyType === 'file' || $propertyType === 'file_info') && !$isMultiple) {
                return $this->wrapResized($propertyType === 'file_info' ? null : '', $resize);
            }
            return $this->wrapResized($this->getEmptyValue($propertyType), $resize);
        }

        switch ($propertyType) {
            case 'file_info':
                if ($isMultiple) {
                    return $this->transformMultipleFileInfos($values);
                }
                if (!empty($values[0])) {
                    $fileId = is_array($values[0]) ? ($values[0]['ID'] ?? null) : $values[0];
                    return $fileId ? $this->buildFileInfo($fileId) : null;
                }
                return null;

            case 'file':
                if ($isMultiple) {
                    if ($resize !== null) {
                        return $this->transformMultipleFilesResized($values, $resize);
                    }
                    return $this->transformMultipleFiles($values);
                }
                $fileId = !empty($values[0])
                    ? (is_array($values[0]) ? ($values[0]['ID'] ?? null) : $values[0])
                    : null;
                $original = $fileId ? \CFile::GetPath($fileId) : null;
                if ($resize !== null) {
                    $resized = $fileId ? $this->getImageProcessor()->resize($fileId, $resize) : null;
                    return ['VALUE' => $resized ?? $original, 'ORIGINAL' => $original];
                }
                return $original;

            case 'text':
                if ($isMultiple) {
                    $textValues = [];
                    foreach ($values as $value) {
                        if (is_array($value) && isset($value['TEXT'])) {
                            $textValues[] = $value['TEXT'];
                        } else {
                            $textValues[] = (string)$value;
                        }
                    }
                    return $textValues;
                }
                $value = $values[0];
                if (is_array($value) && isset($value['TEXT'])) {
                    return $value['TEXT'];
                }
                return (string)$value;

            case 'enum':
                if ($isMultiple) {
                    return !empty($enumValues) ? $enumValues : [];
                }
                return !empty($enumValues[0]) ? $enumValues[0] : null;

            case 'element':
                if ($isMultiple) {
                    return array_map('intval', $values);
                }
                return !empty($values[0]) ? (int)$values[0] : null;

            case 'string':
            default:
                if ($isMultiple) {
                    return array_map('strval', $values);
                }
                return (string)$values[0];
        }
    }

    /**
     * Получить текстовое значение enum свойства
     *
     * @param int $propertyId ID свойства
     * @param mixed $enumId ID enum значения
     * @return string Текстовое значение enum
     */
    private function getEnumValue(int $propertyId, $enumId): string
    {
        $result = PropertyEnumerationTable::getList([
            'filter' => ['=PROPERTY_ID' => $propertyId, '=ID' => (int)$enumId],
            'select' => ['VALUE'],
            'limit' => 1,
        ]);

        if ($row = $result->fetch()) {
            return $row['VALUE'];
        }

        return '';
    }

    /**
     * Преобразовать массив ID файлов в массив URL путей
     *
     * @param array $fileIds Массив ID файлов
     * @return array Массив URL путей файлов
     */
    private function transformMultipleFiles(array $fileIds): array
    {
        $filePaths = [];

        foreach ($fileIds as $fileId) {
            if (!empty($fileId)) {
                $id = is_array($fileId) ? ($fileId['ID'] ?? null) : $fileId;
                if ($id) {
                    $filePath = \CFile::GetPath($id);
                    if ($filePath) {
                        $filePaths[] = $filePath;
                    }
                }
            }
        }

        return $filePaths;
    }

    /**
     * Преобразовать массив ID файлов в пары URL: ресайз (webp) + оригинал
     *
     * Не-изображения (видео, документы) ресайз пропускает - в VALUE остаётся оригинал,
     * порядок и соответствие индексов VALUE/ORIGINAL сохраняются.
     *
     * @param array $fileIds Массив ID файлов
     * @param array $resize ['width' => W, 'height' => H]
     * @return array{VALUE: array, ORIGINAL: array}
     */
    private function transformMultipleFilesResized(array $fileIds, array $resize): array
    {
        $resized = [];
        $originals = [];

        foreach ($fileIds as $fileId) {
            $id = is_array($fileId) ? ($fileId['ID'] ?? null) : $fileId;
            if (!$id) {
                continue;
            }
            $original = \CFile::GetPath($id);
            if (!$original) {
                continue;
            }
            $originals[] = $original;
            $resized[] = $this->getImageProcessor()->resize($id, $resize) ?? $original;
        }

        return ['VALUE' => $resized, 'ORIGINAL' => $originals];
    }

    /**
     * Обернуть пустое значение в пару VALUE/ORIGINAL при заданном resize
     *
     * @param mixed $value
     * @return mixed
     */
    private function wrapResized($value, ?array $resize)
    {
        if ($resize === null) {
            return $value;
        }
        return ['VALUE' => $value, 'ORIGINAL' => $value];
    }

    /**
     * Получить полную информацию о файле по его ID
     *
     * @param int|string $fileId ID файла в b_file
     * @return array{SRC: string, SIZE: int, FILE_SIZE: string, ORIGINAL_NAME: string}|null
     */
    private function buildFileInfo($fileId): ?array
    {
        $fileArray = \CFile::GetFileArray($fileId);
        if (!$fileArray) {
            return null;
        }

        $ext = strtoupper(pathinfo($fileArray['ORIGINAL_NAME'] ?? $fileArray['FILE_NAME'] ?? '', PATHINFO_EXTENSION));
        $size = (int)($fileArray['FILE_SIZE'] ?? 0);

        return [
            'SRC' => $fileArray['SRC'],
            'SIZE' => $size,
            'FILE_SIZE' => ($ext ? $ext . ', ' : '') . self::formatBytes($size),
            'ORIGINAL_NAME' => $fileArray['ORIGINAL_NAME'] ?? $fileArray['FILE_NAME'] ?? '',
        ];
    }

    /**
     * Преобразовать массив ID файлов в массив с полной информацией
     *
     * @param array $fileIds Массив ID файлов
     * @return array Массив информации о файлах
     */
    private function transformMultipleFileInfos(array $fileIds): array
    {
        $result = [];

        foreach ($fileIds as $fileId) {
            if (!empty($fileId)) {
                $id = is_array($fileId) ? ($fileId['ID'] ?? null) : $fileId;
                if ($id) {
                    $info = $this->buildFileInfo($id);
                    if ($info) {
                        $result[] = $info;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Форматировать размер в байтах в человекочитаемый вид
     */
    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024) . ' KB';
        }
        return $bytes . ' B';
    }

    /**
     * Получить пустое значение для типа свойства
     *
     * @param string $propertyType Тип свойства
     * @return mixed Пустое значение
     */
    private function getEmptyValue(string $propertyType)
    {
        switch ($propertyType) {
            case 'file':
            case 'element':
                return [];
            case 'file_info':
            case 'enum':
                return null;
            case 'text':
            case 'string':
            default:
                return '';
        }
    }

    /**
     * Собрать список полей с typograph: true из конфига
     * Проверяет и properties, и стандартные поля (include_standard_fields)
     */
    private function resolveTypographFields(array $config): array
    {
        $fields = [];

        // Свойства с typograph
        foreach ($config['properties'] ?? [] as $code => $propConfig) {
            if (!empty($propConfig['typograph'])) {
                $fields[] = $code;
            }
        }

        // Стандартные поля с typograph (если fields задан явно)
        foreach ($config['fields'] ?? [] as $code => $fieldConfig) {
            if (!empty($fieldConfig['typograph']) && !in_array($code, $fields)) {
                $fields[] = $code;
            }
        }

        return $fields;
    }

    /**
     * Применить типограф к указанным полям элемента
     */
    private function applyTypograph(array $item, array $typographFields): array
    {
        $typographer = $this->getTypographer();

        foreach ($typographFields as $fieldName) {
            if (!isset($item[$fieldName])) {
                continue;
            }

            $value = $item[$fieldName];

            if (is_string($value) && $value !== '') {
                $item[$fieldName] = $typographer->process($value);
            } elseif (is_array($value)) {
                // Множественные свойства
                foreach ($value as $k => $v) {
                    if (is_string($v) && $v !== '') {
                        $value[$k] = $typographer->process($v);
                    }
                }
                $item[$fieldName] = $value;
            }
        }

        return $item;
    }
}
