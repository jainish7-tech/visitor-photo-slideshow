<?php /** Closes the page. Expects $script (file in assets/js/). */ ?>
<script>window.APP_CONFIG = <?= json_encode(app_public_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script type="module" src="assets/js/<?= e($script) ?>"></script>
</body>
</html>
