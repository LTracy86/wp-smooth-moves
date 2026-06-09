<?php
// Exact current homepage content -> ACF values for post 7. Nowdoc avoids escaping.
$sd_text = <<<'TXT'
As a sound designer, I'm dedicated to crafting immersive auditory experiences. My work is driven by a profound passion for sound, and I specialize in blending field recordings with innovative editing techniques and synthesis to create captivating sonic landscapes.<br><br>I have a deep love for field recording, capturing raw and organic sounds from diverse environments – bustling city streets, tranquil natural settings, and beyond.<br><br>Through meticulous editing and manipulation, I transform these recordings into new sonic worlds. Whether I'm creating ambient soundscapes, designing dynamic sound effects, or composing bespoke audio environments, I ensure that every sound contributes to telling the story of the project.
TXT;

$ml_text = <<<'TXT'
<b></b>At my studio, every student receives individualized instruction tailored to their unique strengths, weaknesses, and learning style. With a friendly teaching approach, I aim to merge the rigorous technical training from my classical background with a modernized method. My goal is to cultivate well-rounded musicians who not only master their instrument but also develop their own voice through a deep understanding and connection to the music they create. <br><br>I emphasize the foundational elements of music theory, technique, ear training, and improvisation, and believe they play a pivotal role in shaping well-rounded musicianship and artistic expression.<br><br>In addition to offering in-person lessons in the Los Angeles area, I provide remote instruction via Zoom. My remote teaching setup includes multiple camera angles, light-up keyboard and pedal animations, and instant score notation/chord identification.<br><br>Send me a message for a free consultation. I'd love to meet you!<i></i><br>
TXT;

$about_text = <<<'TXT'
Greetings and welcome! I'm Adam Coleman, a multi-faceted musician residing in Los Angeles, CA. My expertise includes piano performance, music production, sound design, and composition. I earned my piano performance degrees from the Indiana University Jacobs School of Music (Bachelor of Music, 2017) and the University of Colorado Boulder (Master of Music, 2019). My career has afforded me the remarkable experience of sharing my music on stages spanning the USA, Canada, and Europe.<br><br>When I'm not at the piano, you'll often find me making patches on my modular synthesizer or recording the strange sounds coming from my dishwasher.<br><br>In addition to my own creative endeavors, I've dedicated over 15 years to sharing my passion for music through teaching. Currently, I hold dual roles as the Director of Piano and Instrumental Education, as well as a member of the Piano Faculty at the Parlando School of Musical Arts.<br>
TXT;

$contact_text = <<<'TXT'
<span style="font-weight: normal;">Have a question or just want to say hello? I'd love to hear from you! Send me a message using the contact form below.</span><br>
TXT;

return [
    'hero_title'              => 'Adam<br>Coleman',
    'hero_subtitle'           => 'Musician, Composer, Sound Designer',
    'works_heading'           => 'Works',
    'sound_design_heading'    => 'Sound Design',
    'sound_design_text'       => $sd_text,
    'sd_video_1_url'          => 'https://www.youtube.com/watch?v=6WIZWev9GDw',
    'sd_video_2_url'          => 'https://www.youtube.com/watch?v=W2BB6GqYtIo',
    'sd_video_3_url'          => 'https://www.youtube.com/watch?v=HAwpzkevZ8c',
    'sd_video_4_url'          => 'https://www.youtube.com/watch?v=JBicfGh6IBM',
    'music_lessons_heading'   => 'music Lessons',
    'music_lessons_image'     => 100,
    'music_lessons_text'      => $ml_text,
    'music_lessons_button_text'=> 'VieW Testimonials',
    'music_lessons_button_url'=> 'http://localhost/library/Claude%20Code%20Projects/adam-coleman/testimonials/',
    'about_heading'           => 'About Me',
    'about_text'              => $about_text,
    'about_image'             => 13,
    'contact_heading'         => 'Contact',
    'contact_image'           => 101,
    'contact_text'            => $contact_text,
    'contact_instagram_url'   => 'https://www.instagram.com/_enigmada_/',
    'contact_facebook_url'    => 'https://www.facebook.com/EnigmadaMusic',
    'contact_youtube_url'     => 'https://www.youtube.com/@adamcolemanmusic',
    'contact_spotify_url'     => 'https://open.spotify.com/artist/5nnhKMzTEzgiuTH4W69dPZ?si=nXNaFMdkSaWr-GzmvRSqww',
    'contact_soundcloud_url'  => 'https://soundcloud.com/enigmada',
    'contact_bandcamp_url'    => 'https://enigmada.bandcamp.com/',
];
