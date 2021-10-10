# stream-etl

PHP library for reading big csv, xml and json files without memory limit error. It uses php generators (`yield`) so it doesnt load whole file in ram.

Its on packagist: https://packagist.org

## What you need

- php 7.4 or 8.0
- json, pdo, xmlreader extensions
- composer

## How to install

    composer require t-iovita/stream-etl

## Example

    use Vendor\StreamEtl\Extractor\CsvExtractor;
    use Vendor\StreamEtl\Loader\PdoBatchLoader;
    use Vendor\StreamEtl\Pipeline\Pipeline;

    $pdo = new PDO('mysql:host=localhost;dbname=mydb', 'root', '');

    $loader = new PdoBatchLoader($pdo, 'users', ['id', 'email'], ['id']);

    Pipeline::from(new CsvExtractor('users.csv'))
        ->batchSize(500)
        ->to($loader)
        ->run();

You can also use `XmlExtractor` or `JsonExtractor` if your data is xml or json. If you want to save to file instead of db use `FileStreamLoader`.

## Tests

    vendor/bin/phpunit

## License

MIT
