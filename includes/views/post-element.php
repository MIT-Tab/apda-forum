<?php

if (!defined('ABSPATH')) {
    exit;
}

++$counter;

// Special CSS-class for first post-element in view.
$first_post_class = ($counter == 1) ? 'first-post' : '';

// Special CSS-class for highlighted posts.
$highlight_class = '';

if (!empty($_GET['highlight_post']) && $_GET['highlight_post'] == $post->id) {
    $highlight_class = 'highlight-post';
}

// Special CSS-class for online users.
$user_online_class = ($this->online->is_user_online($post->author_id)) ? 'user-online' : 'user-offline';

$user_data           = get_userdata($post->author_id);
$author_username     = $this->getUsername($post->author_id);
$formatted_post_date = $this->format_date($post->date);

echo '<div class="post-element '.esc_attr($highlight_class).' '.esc_attr($first_post_class).'" id="postid-'.esc_attr($post->id).'">';
	echo '<div class="forum-post-header-container">';
		echo '<div class="post-author '.esc_attr($user_online_class).'">';
			// Show avatar if activated.
			if ($this->options['enable_avatars']) {
				$avatar_size = isset($post_avatar_size) ? $post_avatar_size : apply_filters('asgarosforum_filter_avatar_size', 64);
				echo get_avatar($post->author_id, $avatar_size, '', '', array('force_display' => true));
			}

			echo '<div class="post-author-blocks">';
				echo '<div class="post-author-block-name">';
					// Show username (cache wp_kses_post per author within the topic page).
					if (isset($post_username_cache[$post->author_id])) {
						echo $post_username_cache[$post->author_id];
					} else {
						$username = wp_kses_post(apply_filters('asgarosforum_filter_post_username', $author_username, $post->author_id));
						if (isset($post_username_cache)) {
							$post_username_cache[$post->author_id] = $username;
						}
						echo $username;
					}
					do_action('asgarosforum_after_post_username', $post->author_id);

					// Mentioning name.
					if ($user_data != false) {
						$this->mentioning->render_nice_name($post->author_id);
					}
				echo '</div>';

				if ($user_data != false) {
					echo '<div class="post-author-block-meta">';
						// Show author posts counter if activated.
						if ($this->options['show_author_posts_counter']) {
							$author_posts_i18n = number_format_i18n($post->author_posts);
							echo '<span class="post-counter">'.sprintf(_n('%s Post', '%s Posts', absint($post->author_posts), 'asgaros-forum'), esc_html($author_posts_i18n)).'</span>';
						}

						// Show reputation badges.
						$this->render_reputation_badges($post->author_posts);
					echo '</div>';

					echo '<div class="post-author-block-group">';

						// Show marker for banned user.
						if ($this->permissions->isBanned($post->author_id)) {
							echo '<span class="af-usergroup-tag banned">';
								echo '<i class="fa-solid fa-ban"></i>';
								echo esc_html__('Banned', 'asgaros-forum');
							echo '</span>';
						}

						// Show marker for topic-author.
						if ($this->current_view != 'post' && $this->options['highlight_authors'] && ($counter > 1 || $this->current_page > 0) && $topicStarter != 0 && $topicStarter == $post->author_id) {
							echo '<span class="af-usergroup-tag topic-author">';
								echo '<i class="fa-solid fa-pen-fancy"></i>';
								echo esc_html__('Topic Author', 'asgaros-forum');
							echo '</span>';
						}

						// Show groups of user.
						$usergroups = AsgarosForumUserGroups::getUserGroupsOfUser($post->author_id, 'all', true);

						if (!empty($usergroups)) {
							foreach ($usergroups as $usergroup) {
								echo AsgarosForumUserGroups::render_usergroup_tag($usergroup);
							}
						}

					echo '</div>';
				}

				do_action('asgarosforum_after_post_author', $post->author_id, $post->author_posts);
			echo '</div>';
		echo '</div>';
	echo '</div>';

    echo '<div class="post-wrapper">';
        // Post header.
        echo '<div class="forum-post-header">';
            echo '<div class="forum-post-date">';
                // Show post counter.
                if ($this->current_view != 'post') {
                    echo '<a href="'.esc_url($this->rewrite->get_post_link($post->id, $this->current_topic, ($this->current_page + 1))).'">#'.absint(($this->options['posts_per_page'] * $this->current_page) + $counter).'</a> &middot; ';
                }

                echo esc_html($formatted_post_date);
            echo '</div>';

            if ($this->current_view != 'post') {
                echo $this->show_post_menu($post->id, $post->author_id, $counter, $post->date);
            }
        echo '</div>';

        // Post message.
        echo '<div class="post-message">';
            // Initial escaping (reuse hoisted allowed_html when provided by showTopic).
            if (!isset($allowed_html)) {
                $allowed_html           = wp_kses_allowed_html('post');
                $allowed_html['iframe'] = array(
                    'width'           => array(),
                    'height'          => array(),
                    'src'             => array(),
                    'frameborder'     => array(),
                    'allowfullscreen' => array(),
                );
            }
            $post_content           = wp_kses($post->text, $allowed_html);
            $post_content           = stripslashes($post_content);
            $post_content_autop     = wpautop($post_content);

            echo '<div id="post-quote-container-'.esc_attr($post->id).'" style="display: none;"><blockquote><div class="quotetitle">'.esc_html__('Quote from', 'asgaros-forum').' '.$author_username.' '.sprintf(__('on %s', 'asgaros-forum'), $formatted_post_date).'</div>'.$post_content_autop.'</blockquote><br></div>';

            $needs_reautop = false;
            // Apply embedding-shortcodes if shortcodes are allowed.
			if ($this->options['allow_shortcodes'] && strpos($post_content, '[') !== false) {
				global $wp_embed;
				$post_content  = $wp_embed->run_shortcode($post_content);
                $needs_reautop = true;
			}

            // Automatically embed contents if enabled.
            if ($this->options['embed_content'] && stripos($post_content, 'http') !== false) {
                global $wp_embed;
				$post_content  = $wp_embed->autoembed($post_content);
                $needs_reautop = true;
            }

            // Wrap paragraphs (reuse quote wpautop output when content was not altered by embeds).
            $post_content = $needs_reautop ? wpautop($post_content) : $post_content_autop;

            // Render shortcodes.
            $post_content = $this->shortcode->render_post_shortcodes($post_content);

            // Create nicename-links.
            $post_content = $this->mentioning->nice_name_to_link($post_content);

            // This function has to be called at last to ensure that we dont break links to mentioned users.
            if (stripos($post_content, 'http') !== false || stripos($post_content, 'www.') !== false || strpos($post_content, '@') !== false) {
                $post_content = make_clickable($post_content);
            }

            // Apply custom filters.
            $post_content = apply_filters('asgarosforum_filter_post_content', $post_content, $post->id);

            echo $post_content;
            echo $this->uploads->show_uploaded_files($post->id, $post->uploads);

            do_action('asgarosforum_after_post_message', $post->author_id, $post->id);
        echo '</div>';

        // Show post footer when the topic is approved.
        $topic_is_approved = isset($is_topic_approved) ? $is_topic_approved : $this->approval->is_topic_approved($this->current_topic);
        if ($topic_is_approved) {
            echo '<div class="post-footer">';
                $this->reactions->render_reactions_area($post->id, $post->author_id);

                echo '<div class="post-meta">';
                    if ($this->options['show_edit_date'] && (strtotime($post->date_edit) > strtotime($post->date))) {
                        echo '<span class="post-edit-date">';

                        // Show who edited a post (when the information exist in the database).
                        if ($post->author_edit) {
                            printf(__('Last edited on %1$s by %2$s', 'asgaros-forum'), $this->format_date($post->date_edit), $this->getUsername($post->author_edit));
                        } else {
                            printf(__('Last edited on %s', 'asgaros-forum'), $this->format_date($post->date_edit));
                        }

                        echo '</span>';
                    }
                echo '</div>';
            echo '</div>';

            $this->reactions->render_reactions_summary_area($post->id);
        }

        // Show signature (cache sanitized HTML per author within the topic page).
        if ($this->current_view != 'post') {
            if (isset($post_sig_html_cache[$post->author_id])) {
                echo $post_sig_html_cache[$post->author_id];
            } else {
                $signature = $this->get_signature($post->author_id);
                $sig_html  = ($signature !== false)
                    ? '<div class="signature">'.($this->options['signatures_html_allowed'] ? wp_kses_post($signature) : $signature).'</div>'
                    : '';
                if (isset($post_sig_html_cache)) {
                    $post_sig_html_cache[$post->author_id] = $sig_html;
                }
                echo $sig_html;
            }
        }

    echo '</div>';
echo '</div>';

do_action('asgarosforum_after_post');
