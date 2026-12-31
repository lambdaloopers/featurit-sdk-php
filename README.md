# FeaturIT SDK for PHP

<p>
<a href="https://travis-ci.org/laravel/framework"><img src="https://travis-ci.org/featurit/featurit-sdk-php.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/featurit/featurit-sdk-php"><img src="https://img.shields.io/packagist/dt/featurit/featurit-sdk-php" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/featurit/featurit-sdk-php"><img src="https://img.shields.io/packagist/v/featurit/featurit-sdk-php" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/featurit/featurit-sdk-php"><img src="https://img.shields.io/packagist/l/featurit/featurit-sdk-php" alt="License"></a>
</p>

PHP client for the FeaturIT Feature Flag management platform.

## Description

This package aims to simplify the integration of the FeaturIT API in a PHP project.

## Getting started

### Dependencies

* PHP >= 8.0
* psr/http-client-implementation
* psr/simple-cache-implementation

### Installing

`composer require featurit/featurit-sdk-php`

If there's no package providing psr/http-client-implementation, 
visit https://packagist.org/providers/psr/http-client-implementation and choose the package
that better suits your project.

If there's no package providing psr/simple-cache-implementation,
visit https://packagist.org/providers/psr/simple-cache-implementation and choose the package
that better suits your project.

### Basic Usage

```
$featurit = new \Featurit\Client\Featurit(
    'my-tenant-subdomain', 
    'my-environment-key'
);

$isFeatureFlagActive = $featurit->isActive('MY_FEATURE_NAME');

if ($isFeatureFlagActive) {
    my_feature_code();
}
```

### Segmentation Usage

This is useful when you want to show different versions of your features
to your users depending on certain attributes.

```
$featurit = new \Featurit\Client\Featurit(
    'my-tenant-subdomain', 
    'my-environment-key'
);

$userContext = new \Featurit\Client\Modules\Segmentation\DefaultFeaturitUserContext(
    '1234',
    '123af503',
    '192.168.1.1',
    [
        'role' => 'ADMIN',
        'email' => 'featurit.tech@gmail.com',
    ] 
);

$featurit->setUserContext($userContext);

$isFeatureFlagActive = $featurit->isActive('MY_FEATURE_NAME');

if ($isFeatureFlagActive) {
    $featureVersion = $featurit->version('MY_FEATURE_NAME');
    
    if ($featureVersion == 'v1') {
        my_feature_v1_code();
    } else if ($featureVersion == 'v2') {
        my_feature_v2_code();
    }
}
```

### Creating a UserContextProvider

In some cases you want to fill the UserContext data once and 
forget about it when checking for feature flags.

If that is your case you can implement your own UserContextProvider
and pass it to the Featurit client constructor (we recommend using our builder 
in order to create a new Featurit client).

```
class MyFeaturitUserContextProvider implements FeaturitUserContextProvider

    public function getContext(): FeaturitUserContext
    {
        $contextData = get_my_context_data();
        
        return new DefaultFeaturitUserContext(
            $contextData['userId'],
            $contextData['sessionId'],
            $contextData['ipAddress'],
            [
                'role' => $contextData['role'],
                ...
            ]
        );
    }
}
```

### Event Tracking

In order to track some event in your application, you can add this once the event has happened:

```
$featurit = new \Featurit\Client\Featurit(
    'my-tenant-subdomain', 
    'my-environment-key'
);

$userContext = new \Featurit\Client\Modules\Segmentation\DefaultFeaturitUserContext(
    '1234',
    '123af503',
    '192.168.1.1',
    [
        'role' => 'ADMIN',
        'email' => 'featurit.tech@gmail.com',
    ] 
);

$featurit->setUserContext($userContext);

$featurit->trackPerson();

// trackPerson will track a new Person with the data set in the FeaturitUserContext.

$featurit->track('MY_EVENT_NAME', [
    'a_property_name' => 'a_property_value',
    'another_property_name' => 'another_property_value',
]);
```

All the events and people you track in the same request will be accumulated and associated to the current
FeaturitUserContext, if for some reason you want to send the data immediately, you can do as follows:

```
$featurit->flush();
```

### Custom API URL (Relay Proxy)

By default the SDK gets the flags from `https://my-tenant-subdomain.featurit.com/api/v1`.
If you run a relay proxy, the SDK can get the flags from it and fall back to FeaturIT when the relay fails.
The URL must include the API version path; the SDK appends the environment key and the endpoint.

```
$featurit = (new \Featurit\Client\FeaturitBuilder())
    ->setTenantIdentifier('my-tenant-subdomain')
    ->setApiKey('my-environment-key')
    ->setApiUrl('https://relay.example.com/api/v1')
    ->build();

// Flags: https://relay.example.com/api/v1/my-environment-key/feature-flags,
// then FeaturIT if the relay fails.
```

- The SDK always asks the API URL first.
- A network error, a timeout or a `5xx` from the API URL: the SDK asks FeaturIT.
- A `404` from the API URL: the SDK throws `InvalidApiKeyException`, without asking FeaturIT. Check the environment key, and that the URL includes the API version path.
- A `3xx` or any other `4xx` from the API URL: the SDK uses the last flags it stored, without asking FeaturIT.
- When the API URL is down, each refresh waits for the HTTP client timeout before asking FeaturIT.
- Analytics and tracking always go to FeaturIT, never to the API URL.

If the API URL is not set, or is an empty string, the SDK asks FeaturIT only.
The tenant identifier is still required with an API URL: FeaturIT is the fallback, and analytics and tracking use it.

The API URL must be an absolute `http` or `https` URL with a host, without a query or a fragment; otherwise `setApiUrl()` throws an `InvalidArgumentException`.

To limit how long the SDK waits for an answer, set a timeout in your HTTP client.
For example, with `php-http/curl-client`:

```
$httpClient = new \Http\Client\Curl\Client(null, null, [
    CURLOPT_TIMEOUT => 2, // Seconds. Choose the value that fits your application.
]);

$featurit = (new \Featurit\Client\FeaturitBuilder())
    ->setTenantIdentifier('my-tenant-subdomain')
    ->setApiKey('my-environment-key')
    ->setApiUrl('https://relay.example.com/api/v1')
    ->setHttpClientBuilder(new \Featurit\Client\HttpClient\ClientBuilder($httpClient))
    ->build();
```

The timeout applies to every request of the SDK. Use an HTTPlug client or adapter,
so that the SDK can ask FeaturIT when the API URL times out.

### Authors

FeaturIT

https://www.featurit.com

featurit.tech@gmail.com