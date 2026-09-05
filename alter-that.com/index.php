<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ALTERTHAT</title>
    <link rel="icon" type="image/jpeg" href="logo.jpeg">
    <!-- Import Google Font: JetBrains Mono -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:ital,wght@0,100..800;1,100..800&display=swap" rel="stylesheet">
    
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            background-color: #ffffff;
            color: #111111;
            font-family: 'JetBrains Mono', monospace;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            min-height: 100dvh;
            padding: 40px 20px;
            text-align: center;
            gap: 24px;
        }

        /* Bagian Logo di Atas */
        .logo-container {
            margin-bottom: auto;
        }

        .logo-container img {
            width: 40px; /* Sesuaikan ukuran logo kecil */
            height: auto;
            object-fit: contain;
        }

        /* Bagian Teks Deskripsi di Tengah */
        .content {
            max-width: 600px;
            padding: 0 20px;
            line-height: 1.6;
            font-size: 0.75rem;
            text-align: left;
        }

        /* Bagian Status Maintenance di Bawah */
        .footer-status {
            font-size: 0.8rem;
            margin-top: auto;
            margin-bottom: 20px;
            letter-spacing: -0.5px;
            display: flex;
            gap: 4px;
            justify-content: center;
        }

        .footer-status p {
            margin: 0;
        }

        .cursor {
            display: inline-block;
            width: 8px;
            height: 1em;
            background-color: #111111;
            animation: blink 0.7s step-end infinite;
            align-self: flex-end;
            margin-bottom: 2px;
        }

        @keyframes blink {
            50% { opacity: 0; }
        }

        @media (max-width: 600px) {
            body {
                padding: 30px 16px;
                gap: 20px;
            }

            .content {
                font-size: 0.7rem;
                padding: 0;
            }

            .footer-status {
                font-size: 0.7rem;
                width: 100%;
                max-width: 100%;
                margin-top: auto;
                margin-bottom: 20px;
                justify-content: center;
            }
        }
    </style>
</head>
<body>

    <!-- Logo kecil di atas (ganti 'logo.png' dengan nama file logo kamu) -->
    <div class="logo-container">
        <img src="logo.jpeg" alt="Logo">
    </div>

    <!-- Teks deskripsi tengah -->
    <div class="content">
        <p>ALTERTHAT is a research platform for connecting ideas and building knowledge that evolves toward timeless understanding. Designed to build a sense of wanting to learn more and more.</p>
    </div>

    <!-- Teks bawah -->
    <div class="footer-status">
        <p id="typing-text"></p><span class="cursor"></span>
    </div>

    <script>
        const messages = [
            "The website is under maintenance...",
            "Please come back later.",
            "Thank you for your patience."
        ];

        const el = document.getElementById('typing-text');
        let msgIndex = 0;
        let charIndex = 0;
        let isDeleting = false;

        function type() {
            const current = messages[msgIndex];

            if (isDeleting) {
                el.textContent = current.substring(0, charIndex--);
            } else {
                el.textContent = current.substring(0, charIndex++);
            }

            let speed = isDeleting ? 30 : 60;

            if (!isDeleting && charIndex === current.length + 1) {
                speed = 1500;
                isDeleting = true;
            } else if (isDeleting && charIndex === -1) {
                isDeleting = false;
                charIndex = 0;
                msgIndex = (msgIndex + 1) % messages.length;
                speed = 400;
            }

            setTimeout(type, speed);
        }

        type();
    </script>

</body>
</html>