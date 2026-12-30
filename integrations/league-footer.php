<?php
if (!defined('ABSPATH')) {
    exit;
}
?>
<footer class="home-footer">
    <div class="home-width">
        <span>© <?php echo esc_html(wp_date('Y')); ?> American Parliamentary Debate Association</span>
        <nav aria-label="League directory">
            <a href="<?php echo esc_url(home_url('/about/contacts/')); ?>">Contact APDA</a>
            <a href="<?php echo esc_url(home_url('/about/meet-the-board/')); ?>">Executive Board</a>
            <a href="<?php echo esc_url(home_url('/history/')); ?>">History</a>
        </nav>
    </div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
