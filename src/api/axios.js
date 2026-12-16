import axios from 'axios';

const instance = axios.create({
  baseURL:  'https://bluevult.com/api/citi_crypto_api/api.php',


//  baseURL: import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api.php',
  headers: {
    'Content-Type': 'application/json',
  },
});

instance.interceptors.request.use(
  (config) => {
    const token = localStorage.getItem('access_token');
    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }
    return config;
  },
  (error) => Promise.reject(error)
);

instance.interceptors.response.use(
  (response) => response,
  (error) => {
    const message = error.response?.data?.message || '';
    const isExpired =
      error.response?.status === 401 ||
      /token (has )?expired|invalid token|unauthorized/i.test(message);

    if (isExpired) {
      localStorage.removeItem('access_token');
      localStorage.removeItem('user');
      const onAdmin = window.location.pathname.startsWith('/admin');
      const target = onAdmin ? '/admin/login' : '/login';
      if (window.location.pathname !== target) {
        window.location.href = `${target}?expired=true`;
      }
    }
    return Promise.reject(error);
  }
);

export default instance;
