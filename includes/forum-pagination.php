<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumPagination {
    private $asgarosforum = null;

    public function __construct($asgarosForumObject) {
        $this->asgarosforum = $asgarosForumObject;
    }

    public function renderTopicOverviewPagination($topic_id, $topic_counter) {
        $num_pages = ceil($topic_counter / $this->asgarosforum->options['posts_per_page']);

        // Only show pagination when there is more than one page.
        if ($num_pages > 1) {
            echo '&nbsp;&middot;&nbsp;<div class="pages">';

            if ($num_pages <= 5) {
                for ($i = 1; $i <= $num_pages; $i++) {
                    $this->render_page_link('topic', $topic_id, $i);
                }
            } else {
                for ($i = 1; $i <= 3; $i++) {
                    $this->render_page_link('topic', $topic_id, $i);
                }

                $link = $this->asgarosforum->get_link('topic', $topic_id, array('part' => $num_pages));
                echo '<a href="'.esc_url($link).'">'.esc_html(_x('Last', 'Last topic', 'asgaros-forum')).' <i class="fas fa-fast-forward"></i></a>';
            }

            echo '</div>';
        }
    }

    public function render_page_link($location, $id, $page) {
        $link = $this->asgarosforum->get_link($location, $id, array('part' => $page));

        echo '<a href="'.esc_url($link).'">'.esc_html(number_format_i18n($page)).'</a>';
    }

    public function renderPagination($location, $sourceID = false, $element_counter = false) {
        $current_page = $this->asgarosforum->current_page;
        $num_pages    = 0;
        $select_url   = $this->asgarosforum->get_link('current', false, false, '', false);

        if ($location == $this->asgarosforum->tables->posts) {
            $count     = $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT COUNT(*) FROM {$location} WHERE parent_id = %d;", $sourceID));
            $num_pages = ceil($count / $this->asgarosforum->options['posts_per_page']);
        } else if ($location == $this->asgarosforum->tables->topics) {
            $count     = $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT COUNT(*) FROM {$location} WHERE parent_id = %d AND approved = 1 AND sticky = 0;", $sourceID));
            $num_pages = ceil($count / $this->asgarosforum->options['topics_per_page']);
        } else if ($location === 'search') {
            $num_pages = ceil($element_counter / $this->asgarosforum->options['topics_per_page']);
            $select_url = $this->asgarosforum->get_link('search', false, $this->asgarosforum->search->get_query_args(), '', false);
        } else if ($location === 'members') {
            $count     = ($this->asgarosforum->memberslist->members_total !== null) ? $this->asgarosforum->memberslist->members_total : count($this->asgarosforum->memberslist->memberslist);
            $num_pages = ceil($count / $this->asgarosforum->options['members_per_page']);
        } else if ($location === 'activity') {
            $count     = $this->asgarosforum->activity->count_activity_data(true);
            $num_pages = ceil($count / $this->asgarosforum->options['activities_per_page']);
        } else if ($location === 'history') {
            $user_id   = $this->asgarosforum->current_element;
            $count     = $this->asgarosforum->profile->count_post_history_by_user($user_id);
            $num_pages = ceil($count / 50);
        } else if ($location === 'unread') {
            $num_pages = ceil($element_counter / 50);
        } else if ($location === 'unapproved') {
            $num_pages = ceil($element_counter / 50);
        }

        // Only show pagination when there is more than one page.
        if ($num_pages > 1) {
            $out = '<div class="pages">';
			// First page
			if ($current_page >= 2) {
				$link = remove_query_arg('part', $select_url);
				$out .= '<a href="'.esc_url($link).'"><i class="fas fa-fast-backward"></i></a>';
			}

			// Previous page
			if ($current_page >= 1) {
				$link = add_query_arg('part', ($current_page + 1) - 1, $select_url);
				$out .= '<a href="'.esc_url($link).'"><i class="fas fa-step-backward"></i> '.__('Previous', 'asgaros-forum').'</a>';
			}

			$out .= '<strong>'.sprintf(__('Page %1$s of %2$s', 'asgaros-forum'), number_format_i18n($current_page + 1), number_format_i18n($num_pages)).'</strong>';

			// Next page
			if (($current_page + 1) < $num_pages) {
				$link = add_query_arg('part', ($current_page + 1) + 1, $select_url);
				$out .= '<a href="'.esc_url($link).'">'.__('Next', 'asgaros-forum').' <i class="fas fa-step-forward"></i></a>';
			}

			// Last page
			if (($current_page + 1) < ($num_pages - 1)) {
				$link = add_query_arg('part', $num_pages, $select_url);
				$out .= '<a href="'.esc_url($link).'"><i class="fas fa-fast-forward"></i></a>';
			}

            $out .= '</div>';
            return $out;
        } else {
            return false;
        }
    }
}
