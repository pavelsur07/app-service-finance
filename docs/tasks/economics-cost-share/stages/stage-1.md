# Stage 1 — расчёт, API и XLSX
База 5b332990, HIGH-LOCAL. SkuMetrics, Filter, ReportBuilder, MetricsResponse, XlsxExporter и два теста.
Два красных теста до реализации, затем 86 тестов модуля и 965 проверок успешно. PHPStan и CS на 7 файлах чистые с пользователем контейнера и .php-cs-fixer.php (dist требует другого выравнивания старого PHPDoc).
Проверены знак, точность, сортировка, агрегаты, нулевая выручка и экспорт. Выборки и R2 прежние. Внутреннее ревью 0 BLOCKER, 0 IMPORTANT. Внешнее на handoff. Далее Stage 2.
