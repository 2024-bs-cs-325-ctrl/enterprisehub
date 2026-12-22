<?php /** @var string $content */ ?>
<!DOCTYPE html>
<html lang="en">
<head>
<?= \App\Core\View::partial('head', ['title' => 'Error']) ?>
</head>
<body>
<?= $content ?>
</body>
</html>
