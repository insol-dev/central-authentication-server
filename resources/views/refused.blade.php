<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign-in failed</title>
    <style>
        body { max-width: 32rem; margin: 15vh auto; padding: 0 1.5rem; font-family: system-ui, sans-serif; line-height: 1.5; }
    </style>
</head>
<body>
    <h1>Sign-in failed</h1>
    <p>{{ $message }}</p>
    <p><a href="{{ $retryUrl }}">Try again</a></p>
</body>
</html>
