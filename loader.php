
<style>

  #global-loader {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: #efefef; 
    z-index: 99999;
    display: flex;
    justify-content: center;
    align-items: center;
    transition: opacity 0.4s ease, visibility 0.4s ease;
  }

  /* Menyembunyikan loader */
  #global-loader.hidden {
    opacity: 0;
    visibility: hidden;
  }

  /* Wadah untuk menyatukan lingkaran dan logo */
  .loader-wrapper {
    position: relative;
    width: 80px; 
    height: 80px;
    display: flex;
    justify-content: center;
    align-items: center;
  }

  /* Garis lingkaran yang berputar di luar */
  .spinner-ring {
    position: absolute;
    width: 100%;
    height: 100%;
    border: 4px solid #bdbdbd; 
    border-top: 4px solid #111; 
    border-radius: 50%;
    animation: spin 1s linear infinite;
  }

  /* Logo di tengah lingkaran */
  .loader-logo {
    width: 45px; 
    height: auto;
    border-radius: 50%; 
    z-index: 10; 
  }

  /* Animasi berputar */
  @keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
  }
</style>

<div id="global-loader">
  <div class="loader-wrapper">
    <!-- Garis yang berputar -->
    <div class="spinner-ring"></div>
    <!-- Logo kamu di tengah -->
    <img src="11newlogo1.png" alt="Loading..." class="loader-logo">
  </div>
</div>

 <script>
  // 1. HILANGKAN loader saat halaman sudah selesai dimuat sepenuhnya
  window.addEventListener('load', function() {
    const loader = document.getElementById('global-loader');
    if (loader) {
      loader.classList.add('hidden');
    }
  });

  // 2. MUNCULKAN loader saat mengklik link (pindah halaman)
  document.querySelectorAll('a').forEach(link => {
    link.addEventListener('click', function(e) {
      // Abaikan jika link membuka tab baru (target="_blank"), cuma hash (#), atau href kosong
      const href = this.getAttribute('href');
      if (this.target === '_blank' || !href || href.startsWith('#') || href.startsWith('javascript:')) {
        return; 
      }
      
      const loader = document.getElementById('global-loader');
      if (loader) {
        loader.classList.remove('hidden');
      }
    });
  });

  // 3. MUNCULKAN loader saat form di-submit
  document.querySelectorAll('form').forEach(form => {
    form.addEventListener('submit', function() {
      const loader = document.getElementById('global-loader');
      if (loader) {
        loader.classList.remove('hidden');
      }
    });
  });

  // Opsional: Sembunyikan loader jika user klik tombol "Back" di browser
  window.addEventListener('pageshow', function(event) {
    if (event.persisted) {
      const loader = document.getElementById('global-loader');
      if (loader) {
        loader.classList.add('hidden');
      }
    }
  });
</script>