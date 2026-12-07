import http from 'k6/http';
import { check } from 'k6';
import { Trend } from 'k6/metrics';

const baseUrl = __ENV.BASE_URL || 'http://localhost:8080';
const homePageDuration = new Trend('home_page_duration', true);
const healthEndpointDuration = new Trend('health_endpoint_duration', true);

export const options = {
  stages: [
    { duration: '20s', target: 10 },
    { duration: '1m', target: 10 },
    { duration: '20s', target: 0 },
  ],
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<500'],
    home_page_duration: ['p(95)<500'],
    health_endpoint_duration: ['p(95)<250'],
  },
};

export default function () {
  const page = http.get(`${baseUrl}/`);
  homePageDuration.add(page.timings.duration);
  check(page, {
    'home page returns 200': (response) => response.status === 200,
    'home page shows Google sign-in': (response) =>
      response.body.includes('Continue with Google'),
  });

  const health = http.get(`${baseUrl}/health`);
  healthEndpointDuration.add(health.timings.duration);
  check(health, {
    'health endpoint returns 200': (response) => response.status === 200,
    'health endpoint reports healthy': (response) =>
      response.json('status') === 'ok',
  });
}
