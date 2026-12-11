<!DOCTYPE html>
<html lang="{{lang}}">
  <head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="[*longtitle*]">
    <title>[*pagetitle*]</title>
  </head>
  <body>
    <style>
      @import url("https://fonts.googleapis.com/css2?family=Inter:wght@100..900&display=swap");

      * {
        box-sizing: border-box;
      }

      :root {
        --c-brand: #009688;
      }

      body {
        font-family: "Inter", sans-serif;
        font-weight: 300;
        background-color: #161823;
        background: radial-gradient(
            farthest-corner at 80% bottom,
            #27333e 0%,
            transparent 70%
          ),
          radial-gradient(farthest-corner at 40% 0, #283649 0%, #161823 40%);
        color: #999;
        display: flex;
        align-items: center;
        min-height: 100vh;
        margin: 0;
        padding: 0;
      }

      h1 {
        color: #fff;
        font-weight: 100;
        font-size: clamp(2rem, 5vw, 3rem);
      }
      h2,
      h3 {
        font-size: 18px;
        color: #fff;
      }

      a {
        color: inherit;
      }

      svg {
        fill: currentColor;
      }

      .content {
        max-width: 968px;
        margin: 0 auto;
        padding: 0 15px;
      }

      .links-card {
        margin: 40px 0;
        display: grid;
        gap: 20px;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
      }

      .links-card__icon {
        width: 56px;
        height: 56px;
        padding: 10px;
        color: var(--c-brand);
        background-color: #161823;
        border-radius: 50%;
      }

      .links-card__item {
        padding: 20px;
        background-color: rgba(255, 255, 255, 0.05);
        background-image: radial-gradient(
          farthest-corner at top right,
          rgba(0, 150, 136, 0.2) 0%,
          transparent 40%
        );
        text-decoration: none;
        border: 1px solid #444444;
        border-radius: 20px;
        transition: all 0.3s;
      }

      .links-card__item:hover {
        background-image: radial-gradient(
          farthest-corner at top right,
          rgba(0, 150, 136, 0.4) 0%,
          transparent 40%
        );
        background-color: rgba(255, 255, 255, 0.1);
      }

      .links-card__item h3 {
        transition: color 0.3s;
      }

      .links-card__item:hover h3 {
        color: var(--c-brand);
      }

      .footer {
        margin-top: 60px;
        font-size: 0.75em;
        border-top: 1px solid rgba(255, 255, 255, 0.1);
      }
      .footer a {
        color: var(--c-brand);
      }
    </style>

    <div class="content">
      <img src="{{logo}}" alt="Evolution CMS" />
      <h1>{{heading}}</h1>
      <p>{{intro}}</p>

      <h2>{{join_heading}}</h2>
      <p>{{join_text}}</p>
      <div class="links-card">
        <a href="{{docs_url}}" target="_blank" rel="noopener" class="links-card__item">
          <div class="links-card__icon">
            <svg viewBox="0 0 32 32">
              <g>
                <path d="M28,0H10C9.7,0,9.5,0.1,9.3,0.3l-6,6C3.1,6.5,3,6.7,3,7v24c0,0.6,0.4,1,1,1h24c0.6,0,1-0.4,1-1V1
		C29,0.4,28.6,0,28,0z M9,3.4V6H6.4L9,3.4z M27,30H5V8h5c0.6,0,1-0.4,1-1V2h16V30z"></path>
                <rect x="8" y="14" width="16" height="2"></rect>
                <rect x="8" y="19" width="16" height="2"></rect>
                <rect x="8" y="24" width="16" height="2"></rect>
              </g>
            </svg>
          </div>
          <h3>{{docs_title}}</h3>
          <p>{{docs_text}}</p>
        </a>
        <a href="{{community_url}}" target="_blank" rel="noopener" class="links-card__item">
          <div class="links-card__icon">
            <svg viewBox="0 0 128 128">
              <g>
                <path d="M64,126c34.2,0,62-27.8,62-62S98.2,2,64,2S2,29.8,2,64S29.8,126,64,126z M16,88.7l25.2-0.2c2.8,10.1,7.5,19.9,13.9,28.7   C38,114.4,23.7,103.5,16,88.7z M47.6,47H79c2.3,11,2.3,22.3,0.2,33.3l-31.6,0.2C45.3,69.4,45.3,58,47.6,47z M63.3,114.9   c-6.3-8.1-10.9-17-13.7-26.4l27.5-0.2C74.2,97.7,69.6,106.7,63.3,114.9z M71.3,117.5c6.6-9,11.3-18.9,14.1-29.3l26.9-0.2   C104.5,103.7,89.3,115,71.3,117.5z M118,64c0,5.6-0.9,11-2.4,16l-28.3,0.2c2-11,1.9-22.2-0.2-33.2h28.1C117,52.3,118,58.1,118,64z    M111.8,39H85.2c-2.9-10-7.5-19.7-13.9-28.5C89,12.9,103.9,23.8,111.8,39z M76.9,39H49.7c2.9-9.2,7.4-17.9,13.6-25.9   C69.5,21.1,74,29.8,76.9,39z M55.1,10.8C48.8,19.5,44.2,29,41.4,39H16.2C23.9,24.3,38.1,13.6,55.1,10.8z M39.5,47   c-2.1,11.1-2.1,22.4-0.1,33.5l-26.7,0.2C10.9,75.4,10,69.8,10,64c0-5.9,1-11.7,2.8-17H39.5z"></path>
              </g>
            </svg>
          </div>
          <h3>{{community_title}}</h3>
          <p>{{community_text}}</p>
        </a>
        <a class="links-card__item" href="https://www.youtube.com/@evolutionlessons" target="_blank" rel="noopener">
          <div class="links-card__icon">
            <svg viewBox="0 0 512 512">
              <path d="M501.303,132.765c-5.887,-22.03 -23.235,-39.377 -45.265,-45.265c-39.932,-10.7 -200.038,-10.7 -200.038,-10.7c0,0 -160.107,0 -200.039,10.7c-22.026,5.888 -39.377,23.235 -45.264,45.265c-10.697,39.928 -10.697,123.238 -10.697,123.238c0,0 0,83.308 10.697,123.232c5.887,22.03 23.238,39.382 45.264,45.269c39.932,10.696 200.039,10.696 200.039,10.696c0,0 160.106,0 200.038,-10.696c22.03,-5.887 39.378,-23.239 45.265,-45.269c10.696,-39.924 10.696,-123.232 10.696,-123.232c0,0 0,-83.31 -10.696,-123.238Zm-296.506,200.039l0,-153.603l133.019,76.802l-133.019,76.801Z" style="fill-rule: nonzero"></path>
            </svg>
          </div>
          <h3>{{video_title}}</h3>
          <p>{{video_text}}</p>
        </a>
        <a href="https://t.me/evo_cms" target="_blank" rel="noopener" class="links-card__item">
          <div class="links-card__icon">
            <svg viewBox="0 0 496 512">
              <path d="M248 8C111 8 0 119 0 256s111 248 248 248 248-111 248-248S385 8 248 8zm121.8 169.9l-40.7 191.8c-3 13.6-11.1 16.9-22.4 10.5l-62-45.7-29.9 28.8c-3.3 3.3-6.1 6.1-12.5 6.1l4.4-63.1 114.9-103.8c5-4.4-1.1-6.9-7.7-2.5l-142 89.4-61.2-19.1c-13.3-4.2-13.6-13.3 2.8-19.7l239.1-92.2c11.1-4 20.8 2.7 17.2 19.5z"></path>
            </svg>
          </div>
          <h3>{{chat_title}}</h3>
          <p>{{chat_text}}</p>
        </a>
      </div>
      <div class="footer">
        <p>
          Copyright © {{year}}. Evolution CMS community edition.
          <a href="https://github.com/evocms-community/" target="_blank" rel="noopener"><b>Github</b></a>
        </p>
      </div>
    </div>
  </body>
</html>
